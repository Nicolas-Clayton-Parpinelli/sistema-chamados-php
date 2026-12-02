<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Domain\AuditAction;
use App\Domain\Limits;
use App\Domain\Role;
use App\Domain\User;
use App\Exception\AuthorizationException;
use App\Exception\BusinessRuleException;
use App\Exception\NotFoundException;
use App\Repository\CompanyRepository;
use App\Repository\UserRepository;
use App\Security\Auth;
use App\Security\DatabaseSessionHandler;
use App\Security\DemoGuard;
use App\Security\Policy;
use App\Support\Validator;

/**
 * Cadastro de usuários (administração) e manutenção do próprio perfil.
 * Desativar uma conta ou redefinir a senha dela encerra as sessões abertas na hora.
 */
final class UserService
{
    public function __construct(
        private readonly Database $db,
        private readonly UserRepository $users,
        private readonly CompanyRepository $companies,
        private readonly Policy $policy,
        private readonly AuditLogger $audit,
        private readonly DemoGuard $demo,
        private readonly DatabaseSessionHandler $sessions,
        private readonly Auth $auth,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function create(User $actor, array $input): int
    {
        $this->authorize($actor);
        $v = $this->validator($input);
        $v->field('password', 'a senha')->required()->password('password_confirmation');
        $v->assertValid();
        $data = $this->payload($v);

        $id = $this->users->create($data + ['password_hash' => password_hash($v->get('password'), PASSWORD_DEFAULT)]);
        $this->audit->log($actor->id, AuditAction::UserCreated, "Usuário #{$id} ({$data['email']}, {$data['role']->label()})");

        return $id;
    }

    /**
     * Primeiro administrador de uma instalação nova (comando bin/console admin:create).
     */
    public function createFirstAdmin(string $name, string $email, string $password): int
    {
        $v = new Validator(['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $password]);
        $v->field('name', 'o nome')->required()->length(Limits::NAME_MIN, Limits::NAME_MAX);
        $v->field('email', 'o e-mail')->required()->email();
        $v->field('password', 'a senha')->required()->password('password_confirmation');
        if ($this->users->emailExists($v->get('email'))) {
            $v->fail('email', 'Já existe um usuário com este e-mail.');
        }
        $v->assertValid();

        $id = $this->users->create([
            'name' => $v->get('name'),
            'email' => $v->get('email'),
            'password_hash' => password_hash($v->get('password'), PASSWORD_DEFAULT),
            'role' => Role::Admin,
            'company_id' => null,
            'phone' => null,
        ]);
        $this->audit->log(null, AuditAction::UserCreated, "Administrador #{$id} criado pelo terminal");

        return $id;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function update(User $actor, int $id, array $input): void
    {
        $this->authorize($actor);
        $target = $this->users->find($id) ?? throw new NotFoundException('Usuário não encontrado.');
        $v = $this->validator($input, $id);
        $v->field('password', 'a senha')->password('password_confirmation');
        $v->assertValid();
        $data = $this->payload($v);
        $newPassword = $v->get('password');

        if ($this->demo->protectsEmail($target->email)
            && ($data['email'] !== $target->email || $data['role'] !== $target->role || $newPassword !== '')) {
            throw new BusinessRuleException('As contas de demonstração não podem ter e-mail, perfil ou senha alterados.');
        }
        if ($target->id === $actor->id && $data['role'] !== Role::Admin) {
            throw new BusinessRuleException('Você não pode remover o seu próprio perfil de administrador.');
        }

        $this->db->transaction(function () use ($actor, $target, $data, $newPassword): void {
            $this->users->update($target->id, $data);
            $this->audit->log($actor->id, AuditAction::UserUpdated, "Usuário #{$target->id} ({$data['email']})");
            if ($newPassword !== '') {
                $this->users->updatePassword($target->id, password_hash($newPassword, PASSWORD_DEFAULT));
                $this->audit->log($actor->id, AuditAction::PasswordReset, "Senha redefinida para o usuário #{$target->id}");
                // Quem estava logado com a senha antiga precisa entrar de novo.
                if ($target->id !== $actor->id) {
                    $this->sessions->destroyUserSessions($target->id);
                }
            }
        });
    }

    public function setActive(User $actor, int $id, bool $active): void
    {
        $this->authorize($actor);

        $this->db->transaction(function () use ($actor, $id, $active): void {
            // Trava os admins antes de conferir a contagem: dois admins não conseguem se desativar ao mesmo tempo.
            $activeAdmins = $this->users->lockActiveAdmins();
            $target = $this->users->find($id) ?? throw new NotFoundException('Usuário não encontrado.');
            if (!$active) {
                if ($target->id === $actor->id) {
                    throw new BusinessRuleException('Você não pode desativar a sua própria conta.');
                }
                if ($this->demo->protectsEmail($target->email)) {
                    throw new BusinessRuleException('As contas de demonstração não podem ser desativadas.');
                }
                if ($target->role === Role::Admin && $target->isActive && $activeAdmins <= 1) {
                    throw new BusinessRuleException('O sistema precisa de pelo menos um administrador ativo.');
                }
            }

            $this->users->setActive($target->id, $active);
            if (!$active) {
                $this->sessions->destroyUserSessions($target->id);
            }
            $this->audit->log(
                $actor->id,
                $active ? AuditAction::UserActivated : AuditAction::UserDeactivated,
                "Usuário #{$target->id} ({$target->email})",
            );
        });
    }

    /**
     * @param array<string, mixed> $input
     */
    public function updateProfile(User $actor, array $input): void
    {
        $v = new Validator($input);
        $v->field('name', 'o nome')->required()->length(Limits::NAME_MIN, Limits::NAME_MAX);
        $v->field('phone', 'o telefone')->phone();
        $v->assertValid();
        $this->users->updateProfile($actor->id, $v->get('name'), $v->nullable('phone'));
        $this->auth->refresh();
    }

    /**
     * @param array<string, mixed> $input
     */
    public function changePassword(User $actor, array $input): void
    {
        if ($this->demo->protectsEmail($actor->email)) {
            throw new BusinessRuleException('A senha das contas de demonstração não pode ser alterada.');
        }
        $v = new Validator($input);
        $v->field('current_password', 'a senha atual')->required();
        $v->field('password', 'a nova senha')->required()->password('password_confirmation');
        if (strlen($v->get('current_password')) > Limits::PASSWORD_INPUT_MAX_BYTES
            || !password_verify($v->get('current_password'), (string) $this->users->passwordHash($actor->id))) {
            $v->fail('current_password', 'A senha atual está incorreta.');
        }
        if ($v->get('password') !== '' && $v->get('password') === $v->get('current_password')) {
            $v->fail('password', 'A nova senha precisa ser diferente da atual.');
        }
        $v->assertValid();

        $this->users->updatePassword($actor->id, password_hash($v->get('password'), PASSWORD_DEFAULT));
        $this->audit->log($actor->id, AuditAction::PasswordChanged);
        // Novo id para esta sessão e logout de todos os outros dispositivos.
        $this->auth->rotateAfterPasswordChange($actor->id);
    }

    public function isProtected(User $user): bool
    {
        return $this->demo->protectsEmail($user->email);
    }

    private function authorize(User $actor): void
    {
        if (!$this->policy->manageUsers($actor)) {
            throw new AuthorizationException();
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function validator(array $input, ?int $exceptId = null): Validator
    {
        $v = new Validator($input);
        $v->field('name', 'o nome')->required()->length(Limits::NAME_MIN, Limits::NAME_MAX);
        $v->field('email', 'o e-mail')->required()->email();
        $v->field('role', 'o perfil')->required()->oneOf(Role::class);
        $v->field('phone', 'o telefone')->phone();

        if ($v->get('email') !== '' && !$v->hasError('email') && $this->users->emailExists($v->get('email'), $exceptId)) {
            $v->fail('email', 'Já existe um usuário com este e-mail.');
        }
        if ($v->get('role') === Role::Client->value) {
            $company = $this->companies->find((int) $v->get('company_id'));
            if ($company === null) {
                $v->fail('company_id', 'Usuários do tipo cliente precisam de uma empresa.');
            } elseif (!$company->isActive) {
                $v->fail('company_id', 'A empresa selecionada está desativada.');
            }
        }

        return $v;
    }

    /**
     * @return array{name: string, email: string, role: Role, company_id: ?int, phone: ?string}
     */
    private function payload(Validator $v): array
    {
        $role = Role::from($v->get('role'));

        return [
            'name' => $v->get('name'),
            'email' => $v->get('email'),
            'role' => $role,
            'company_id' => $role === Role::Client ? (int) $v->get('company_id') : null,
            'phone' => $v->nullable('phone'),
        ];
    }
}
