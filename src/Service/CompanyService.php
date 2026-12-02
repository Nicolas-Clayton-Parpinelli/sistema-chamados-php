<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\AuthorizationException;
use App\Domain\NotFoundException;
use App\Domain\User;
use App\Repository\CompanyRepository;
use App\Security\Policy;
use App\Support\Validator;

class CompanyService
{
    public function __construct(
        private readonly CompanyRepository $companies,
        private readonly Policy $policy,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function create(User $actor, array $input): int
    {
        $this->authorize($actor);
        $data = $this->validate($input);
        $id = $this->companies->create($data);
        $this->audit->log($actor->id, 'company.created', "Empresa #{$id} ({$data['name']})");

        return $id;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function update(User $actor, int $id, array $input): void
    {
        $this->authorize($actor);
        $this->companies->find($id) ?? throw new NotFoundException('Empresa não encontrada.');
        $data = $this->validate($input, $id);
        $this->companies->update($id, $data);
        $this->audit->log($actor->id, 'company.updated', "Empresa #{$id} ({$data['name']})");
    }

    public function setActive(User $actor, int $id, bool $active): void
    {
        $this->authorize($actor);
        $company = $this->companies->find($id) ?? throw new NotFoundException('Empresa não encontrada.');
        $this->companies->setActive($id, $active);
        $this->audit->log($actor->id, $active ? 'company.activated' : 'company.deactivated', "Empresa #{$id} ({$company->name})");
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
        $v->required('name', 'A razão social')->minLength('name', 3, 'A razão social')->maxLength('name', 160, 'A razão social')
            ->required('cnpj', 'O CNPJ')->cnpj('cnpj')
            ->required('email', 'O e-mail')->email('email')->maxLength('email', 160, 'O e-mail')
            ->phone('phone')
            ->maxLength('address', 255, 'O endereço')
            ->maxLength('city', 100, 'A cidade')
            ->state('state');
        if ($v->get('cnpj') !== '' && $this->companies->cnpjExists($v->get('cnpj'), $exceptId)) {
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
