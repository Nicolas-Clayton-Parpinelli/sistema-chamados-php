<?php

declare(strict_types=1);

namespace App;

use Closure;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;

/**
 * Contêiner de injeção de dependências com autowiring por reflexão.
 * Classes são criadas uma única vez (singleton por requisição); valores escalares
 * e casos especiais são registrados com set().
 */
final class Container
{
    /** @var array<string, Closure(self): object> */
    private array $factories = [];

    /** @var array<string, object> */
    private array $instances = [];

    /**
     * @param Closure(self): object $factory
     */
    public function set(string $id, Closure $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    public function instance(string $id, object $object): void
    {
        $this->instances[$id] = $object;
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    public function get(string $id): object
    {
        if (!isset($this->instances[$id])) {
            $this->instances[$id] = isset($this->factories[$id])
                ? ($this->factories[$id])($this)
                : $this->build($id);
        }
        $object = $this->instances[$id];
        if (!$object instanceof $id) {
            throw new RuntimeException("O serviço {$id} não tem o tipo esperado.");
        }

        return $object;
    }

    /**
     * @param class-string $class
     */
    private function build(string $class): object
    {
        if (!class_exists($class)) {
            throw new RuntimeException("Classe não encontrada: {$class}");
        }
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return $reflection->newInstance();
        }

        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                /** @var class-string $dependency */
                $dependency = $type->getName();
                $arguments[] = $this->get($dependency);
            } elseif ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
            } else {
                throw new RuntimeException("Não sei resolver o parâmetro \${$parameter->getName()} de {$class}; registre uma fábrica.");
            }
        }

        return $reflection->newInstanceArgs($arguments);
    }
}
