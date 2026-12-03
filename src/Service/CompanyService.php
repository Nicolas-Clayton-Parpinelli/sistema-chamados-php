<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Domain\AuditAction;
use App\Domain\Limits;
use App\Domain\User;
use App\Exception\AuthorizationException;
use App\Exception\BusinessRuleException;
use App\Exception\NotFoundException;
use App\Repository\CompanyRepository;
use App\Security\DatabaseSessionHandler;
use App\Security\DemoGuard;
use App\Security\Policy;
use App\Support\Validator;

/**
 * Cadastro de empresas clientes. Desativar uma empresa encerra na hora as sessões dos usuários dela.
 */
final class CompanyService
{
    public function __construct(
        private readonly Database $db,
        private readonly CompanyRepository $companies,
        private readonly Policy $policy,
        private readonly AuditLogger $audit,
        private readonly DemoGuard $demo,
        private readonly DatabaseSessionHandler $sessions,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function create(User $actor, array $input): int
    {
        $this->authorize($actor);
        $data = $this->validate($input);

        return $this->db->transaction(function () use ($actor, $data): int {
            $id = $this->companies->create($data);
            $this->audit->log($actor->id, AuditAction::CompanyCreated, "Empresa #{$id} ({$data['name']})");

            return $id;
        });
    }

    /**
     * @param array<string, mixed> $input
     */
    public function update(User $actor, int $id, array $input): void
    {
        $this->authorize($actor);
        $company = $this->companies->find($id) ?? throw new NotFoundException('Empresa não encontrada.');
        $data = $this->validate($input, $id);
        if ($this->demo->protectsCompany($id) && $data['cnpj'] !== $company->cnpj) {
            throw new BusinessRuleException('O CNPJ das empresas da demonstração não pode ser alterado.');
        }
        $this->db->transaction(function () use ($actor, $id, $data): void {
            $this->companies->update($id, $data);
            $this->audit->log($actor->id, AuditAction::CompanyUpdated, "Empresa #{$id} ({$data['name']})");
        });
    }

    public function setActive(User $actor, int $id, bool $active): void
    {
        $this->authorize($actor);
        $company = $this->companies->find($id) ?? throw new NotFoundException('Empresa não encontrada.');
        if (!$active && $this->demo->protectsCompany($id)) {
            throw new BusinessRuleException('As empresas usadas pelas contas de demonstração não podem ser desativadas.');
        }

        $this->db->transaction(function () use ($actor, $company, $active): void {
            $this->companies->setActive($company->id, $active);
            if (!$active) {
                $this->sessions->destroyCompanySessions($company->id);
            }
            $this->audit->log(
                $actor->id,
                $active ? AuditAction::CompanyActivated : AuditAction::CompanyDeactivated,
                "Empresa #{$company->id} ({$company->name})",
            );
        });
    }

    private function authorize(User $actor): void
    {
        if (!$this->policy->manageCompanies($actor)) {
            throw new AuthorizationException();
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, cnpj: string, email: string, phone: ?string, address: ?string, city: ?string, state: ?string}
     */
    private function validate(array $input, ?int $exceptId = null): array
    {
        $v = new Validator($input);
        $v->field('name', 'a razão social')->required()->length(Limits::NAME_MIN, Limits::COMPANY_NAME_MAX);
        $v->field('cnpj', 'o CNPJ')->required()->cnpj();
        $v->field('email', 'o e-mail')->required()->email();
        $v->field('phone', 'o telefone')->phone();
        $v->field('address', 'o endereço')->length(0, Limits::ADDRESS_MAX);
        $v->field('city', 'a cidade')->length(0, Limits::CITY_MAX);
        $v->field('state', 'o estado')->state();
        if ($v->get('cnpj') !== '' && !$v->hasError('cnpj') && $this->companies->cnpjExists($v->get('cnpj'), $exceptId)) {
            $v->fail('cnpj', 'Já existe uma empresa com este CNPJ.');
        }
        $v->assertValid();

        return [
            'name' => $v->get('name'),
            'cnpj' => $v->get('cnpj'),
            'email' => $v->get('email'),
            'phone' => $v->nullable('phone'),
            'address' => $v->nullable('address'),
            'city' => $v->nullable('city'),
            'state' => $v->nullable('state'),
        ];
    }
}
