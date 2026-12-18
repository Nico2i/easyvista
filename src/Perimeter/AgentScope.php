<?php

namespace App\Perimeter;

/**
 * Situation d'un agent dans EasyVista (AM_EMPLOYEE) utile aux périmètres :
 * position de son entité et de sa localisation dans leurs arbres (LFT), et ses fonctions d'encadrement.
 */
final class AgentScope
{
    /** @param list<string> $functions clés de fonctions (chef_service, directeur…) */
    public function __construct(
        public readonly ?int $departmentLft,
        public readonly ?int $locationLft,
        public readonly array $functions = [],
        public readonly string $departmentLabel = '',
    ) {
    }

    public function hasAnyFunction(array $keys): bool
    {
        return [] !== array_intersect($keys, $this->functions);
    }

    /** @return array{d: ?int, l: ?int, f: list<string>, n: string} */
    public function toArray(): array
    {
        return ['d' => $this->departmentLft, 'l' => $this->locationLft, 'f' => $this->functions, 'n' => $this->departmentLabel];
    }

    /** @param array{d: ?int, l: ?int, f: list<string>, n: string} $a */
    public static function fromArray(array $a): self
    {
        return new self($a['d'], $a['l'], $a['f'], $a['n']);
    }
}
