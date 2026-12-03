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
use App\Security\LoginThrottle;
use App\Security\Policy;
use App\Support\Validator;

/**
 * Cadastro de usuários (administração) e manutenção do próprio perfil.
 * Desativar uma conta ou redefinir a senha dela encerra as sessões abertas na hora.
 */
final class UserService
{
    private const PASSWORD_CHANGE = 'password-change';

    public function __construct(
        private readonly Database $db,
        private readonly UserRepository $users,
        private readonly CompanyRepository $companies,
        private readonly Policy $policy,
        private readonly AuditLogger $audit,
        private readonly DemoGuard $demo,
        private readonly DatabaseSessionHandler $sessions,
        private readonly Auth $auth,
        private readonly TicketService $tickets,
        private readonly WorkOrderService $workOrders,
        private readonly LoginThrottle $throttle,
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

        return $this->db->transaction(function () use ($actor, $data, $v): int {
            $id = $this->users->create($data + ['password_hash' => password_hash($v->get('password'), PASSWORD_DEFAULT)]);
            $this->audit->log($actor->id, AuditAction::UserCreated, "Usuário #{$id} ({$data['email']}, {$data['role']->label()})");

            return $id;
        });
    }

    /**
     * Primeiro administrador de uma instalação nova (comando bin/console admin:create).
     */
    public function createFirstAdmin(string $name, string $email, string $password): int
    {
        // Mesmas regras da tela de usuários (validator()), com o perfil fixo em administrador.
        $v = $this->validator([
            'name' => $name,
            'email' => $email,
            'role' => Role::Admin->value,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
        $v->field('password', 'a senha')->required()->password('password_confirmation');
        $v->assertValid();
        $data = $this->payload($v);

        return $this->db->transaction(function () use ($data, $v): int {
            $id = $this->users->create($data + ['password_hash' => password_hash($v->get('password'), PASSWORD_DEFAULT)]);
            $this->audit->log(null, AuditAction::UserCreated, "Administrador #{$id} criado pelo terminal");

            return $id;
        });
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
            $this->guardLastAdmin($target, $data['role'] === Role::Admin);
            // Ordem das travas igual à dos casos de uso de chamado e OS: primeiro os chamados e as OS
            // da pessoa, depois a linha dela. Assim ninguém espera pelo outro em ordem cruzada.
            if ($data['role'] !== $target->role) {
                $this->releaseResponsibilities($actor, $target, $data['role'], 'perfil alterado');
            }
            $this->users->lockForUpdate($target->id) ?? throw new NotFoundException('Usuário não encontrado.');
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
            $target = $this->users->find($id) ?? throw new NotFoundException('Usuário não encontrado.');
            if (!$active) {
                if ($target->id === $actor->id) {
                    throw new BusinessRuleException('Você não pode desativar a sua própria conta.');
                }
                if ($this->demo->protectsEmail($target->email)) {
                    throw new BusinessRuleException('As contas de demonstração não podem ser desativadas.');
                }
                $this->guardLastAdmin($target, keepsAdmin: false);
                if ($target->isActive) {
                    // Chamados e OS primeiro, a linha do usuário depois (mesma ordem dos outros casos de uso).
                    $this->releaseResponsibilities($actor, $target, null, 'usuário desativado');
                }
            }
            $this->users->lockForUpdate($target->id) ?? throw new NotFoundException('Usuário não encontrado.');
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
     * Libera o login de alguém trancado por tentativas vindas de vários lugares. Fica registrado
     * na auditoria quem liberou.
     */
    public function unlockLogin(User $actor, int $id): void
    {
        $this->authorize($actor);
        $target = $this->users->find($id) ?? throw new NotFoundException('Usuário não encontrado.');
        if (!$this->throttle->unlockEmail($target->email)) {
            throw new BusinessRuleException('O login desta pessoa não está bloqueado.');
        }
        $this->audit->log($actor->id, AuditAction::LoginUnlocked, "Usuário #{$target->id} ({$target->email})");
    }

    /**
     * Ids dos usuários da lista que estão com o login bloqueado agora.
     *
     * @param list<User> $users
     * @return list<int>
     */
    public function lockedLogins(array $users): array
    {
        $locked = $this->throttle->lockedEmails(array_map(static fn (User $u): string => $u->email, $users));

        return array_values(array_map(
            static fn (User $u): int => $u->id,
            array_filter($users, static fn (User $u): bool => in_array($u->email, $locked, true)),
        ));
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
        $locked = $this->throttle->lockedForAccount(self::PASSWORD_CHANGE, $actor->id);
        if ($locked > 0) {
            throw new BusinessRuleException('Muitas tentativas com a senha atual errada. Tente de novo em ' . (int) ceil($locked / 60) . ' min.');
        }
        $v = new Validator($input);
        $v->field('current_password', 'a senha atual')->required();
        $v->field('password', 'a nova senha')->required()->password('password_confirmation');
        if (strlen($v->get('current_password')) > Limits::PASSWORD_INPUT_MAX_BYTES
            || !password_verify($v->get('current_password'), (string) $this->users->passwordHash($actor->id))) {
            $this->throttle->hitAccount(self::PASSWORD_CHANGE, $actor->id);
            $v->fail('current_password', 'A senha atual está incorreta.');
        }
        if ($v->get('password') !== '' && $v->get('password') === $v->get('current_password')) {
            $v->fail('password', 'A nova senha precisa ser diferente da atual.');
        }
        $v->assertValid();

        $this->db->transaction(function () use ($actor, $v): void {
            $this->users->updatePassword($actor->id, password_hash($v->get('password'), PASSWORD_DEFAULT));
            $this->throttle->clearAccount(self::PASSWORD_CHANGE, $actor->id);
            $this->audit->log($actor->id, AuditAction::PasswordChanged);
            // Novo id para esta sessão e logout de todos os outros dispositivos.
            $this->auth->rotateAfterPasswordChange($actor->id);
        });
    }

    /**
     * Impede que a mudança deixe o sistema sem nenhum administrador ativo. A contagem acontece sob
     * uma trava consultiva (não trava linhas de usuários), então duas mudanças desse tipo passam uma
     * de cada vez sem disputar travas com os casos de uso de chamado e OS.
     */
    private function guardLastAdmin(User $target, bool $keepsAdmin): void
    {
        if ($target->role === Role::Admin && $target->isActive && !$keepsAdmin && $this->users->countActiveAdminsLocked() <= 1) {
            throw new BusinessRuleException('O sistema precisa de pelo menos um administrador ativo.');
        }
    }

    /**
     * Antes de tirar alguém da função (desativar ou trocar o perfil): os chamados em atendimento
     * dele passam para quem está fazendo a mudança e ele sai das OS em andamento, com as regras
     * normais de continuidade da equipe. Nada fica parado esperando quem não está mais lá.
     */
    private function releaseResponsibilities(User $actor, User $target, ?Role $newRole, string $reason): void
    {
        if ($target->role->isStaff() && ($newRole === null || !$newRole->isStaff())) {
            $this->tickets->transferAllFrom($actor, $target, $reason);
        }
        if ($target->role === Role::Technician && $newRole !== Role::Technician) {
            $this->workOrders->releaseTechnician($actor, $target, ucfirst($reason));
        }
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
