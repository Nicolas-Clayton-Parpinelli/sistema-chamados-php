<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\AuthorizationException;
use App\Domain\DomainException;
use App\Domain\NotFoundException;
use App\Domain\Role;
use App\Domain\User;
use App\Repository\CompanyRepository;
use App\Repository\UserRepository;
use App\Security\Policy;
use App\Support\Validator;

/**
 * Cadastro de usuários (administração) e manutenção do próprio perfil.
 */
class UserService
{
    /**
     * @param list<string> $protectedEmails contas da demonstração que não podem ser alteradas
     */
    public function __construct(
        private readonly UserRepository $users,
        private readonly CompanyRepository $companies,
        private readonly Policy $policy,
        private readonly AuditLogger $audit,
        private readonly array $protectedEmails = [],
    ) {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function create(User $actor, array $input): int
    {
        $this->authorize($actor);
        $v = $this->validator($input);
        $v->required('password', 'A senha')->password('password', 'password_confirmation');
        $v->assertValid();
        $data = $this->payload($v);

        $id = $this->users->create($data + ['password_hash' => password_hash($v->get('password'), PASSWORD_DEFAULT)]);
        $this->audit->log($actor->id, 'user.created', "Usuário #{$id} ({$data['email']}, {$data['role']})");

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
        $v->password('password', 'password_confirmation');
        $v->assertValid();
        $data = $this->payload($v);

        if ($this->isProtected($target) && ($data['email'] !== $target->email || $data['role'] !== $target->role->value || $v->get('password') !== '')) {
            throw new DomainException('As contas de demonstração não podem ter e-mail, perfil ou senha alterados.');
        }
        if ($target->id === $actor->id && $data['role'] !== Role::Admin->value) {
            throw new DomainException('Você não pode remover o seu próprio perfil de administrador.');
        }

        $this->users->update($id, $data);
        if ($v->get('password') !== '') {
            $this->users->updatePassword($id, password_hash($v->get('password'), PASSWORD_DEFAULT));
            $this->audit->log($actor->id, 'user.password_reset', "Senha redefinida para o usuário #{$id}");
        }
        $this->audit->log($actor->id, 'user.updated', "Usuário #{$id} ({$data['email']})");
    }

    public function setActive(User $actor, int $id, bool $active): void
    {
        $this->authorize($actor);
        $target = $this->users->find($id) ?? throw new NotFoundException('Usuário não encontrado.');
        if (!$active && $target->id === $actor->id) {
            throw new DomainException('Você não pode desativar a sua própria conta.');
        }
        if (!$active && $this->isProtected($target)) {
            throw new DomainException('As contas de demonstração não podem ser desativadas.');
        }
        if (!$active && $target->role === Role::Admin && $this->users->countActiveAdmins() <= 1) {
            throw new DomainException('O sistema precisa de pelo menos um administrador ativo.');
        }
        $this->users->setActive($id, $active);
        $this->audit->log($actor->id, $active ? 'user.activated' : 'user.deactivated', "Usuário #{$id} ({$target->email})");
    }

    /**
     * @param array<string, mixed> $input
     */
    public function updateProfile(User $actor, array $input): void
    {
        $v = new Validator($input);
        $v->required('name', 'O nome')->minLength('name', 3, 'O nome')->maxLength('name', 120, 'O nome')->phone('phone');
        $v->assertValid();
        $this->users->updateProfile($actor->id, $v->get('name'), $v->nullable('phone'));
    }

    /**
     * @param array<string, mixed> $input
     */
    public function changePassword(User $actor, array $input): void
    {
        if ($this->isProtected($actor)) {
            throw new DomainException('A senha das contas de demonstração não pode ser alterada.');
        }
        $v = new Validator($input);
        $v->required('current_password', 'A senha atual')
            ->required('password', 'A nova senha')
            ->password('password', 'password_confirmation');
        if (!password_verify($v->get('current_password'), (string) $this->users->passwordHash($actor->id))) {
            $v->fail('current_password', 'A senha atual está incorreta.');
        }
        if ($v->get('password') !== '' && $v->get('password') === $v->get('current_password')) {
            $v->fail('password', 'A nova senha precisa ser diferente da atual.');
        }
        $v->assertValid();

        $this->users->updatePassword($actor->id, password_hash($v->get('password'), PASSWORD_DEFAULT));
        $this->audit->log($actor->id, 'user.password_changed');
    }

    public function isProtected(User $user): bool
    {
        return in_array(mb_strtolower($user->email), $this->protectedEmails, true);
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
        $v->required('name', 'O nome')->minLength('name', 3, 'O nome')->maxLength('name', 120, 'O nome')
            ->required('email', 'O e-mail')->email('email')->maxLength('email', 160, 'O e-mail')
            ->required('role', 'O perfil')->in('role', Role::class)
            ->phone('phone');

        if ($v->get('email') !== '' && $this->users->emailExists($v->get('email'), $exceptId)) {
            $v->fail('email', 'Já existe um usuário com este e-mail.');
        }
        if ($v->get('role') === Role::Client->value) {
            $company = $this->companies->find((int) $v->get('company_id'));
            if ($company === null) {
                $v->fail('company_id', 'Usuários do tipo cliente precisam de uma empresa.');
            }
        }

        return $v;
    }

    /**
     * @return array{name: string, email: string, role: string, company_id: ?int, phone: ?string}
     */
    private function payload(Validator $v): array
    {
        $role = $v->get('role');

        return [
            'name' => $v->get('name'),
            'email' => $v->get('email'),
            'role' => $role,
            'company_id' => $role === Role::Client->value ? (int) $v->get('company_id') : null,
            'phone' => $v->nullable('phone'),
        ];
    }
}
