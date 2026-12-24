<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Util;

use Webmozart\Assert\Assert;

abstract class Filters implements FiltersInterface
{
    protected array $filters;

    protected array $availableFields;

    /**
     * @return static
     */
    #[\Override]
    public static function fromArray(?array $filters): self
    {
        return new static($filters ?? []);
    }

    protected function __construct(array $filters)
    {
        $this->availableFields = $this->getFields();
        if ([] === $this->availableFields) {
            Assert::notEmpty(
                $this->availableFields,
                'The filter class must have at least 1 filter constant.',
            );
        }

        $filters = array_map(StringUtil::trim(...), $filters);

        foreach ($filters as $key => $value) {
            Assert::oneOf(
                $key,
                $this->availableFields,
                '"%s" is not an available filter.',
            );
        }

        $filters = $this->parseFilters($filters);

        $filters = array_filter($filters, $this->notEmpty(...));

        $this->filters = $filters;
    }

    #[\Override]
    public function applied(string $field): bool
    {
        return \array_key_exists($field, $this->filters);
    }

    #[\Override]
    public function get(string $field): mixed
    {
        return $this->filters[$field] ?? null;
    }

    #[\NoDiscard('it returns a new instance')]
    public function set(string $field, mixed $value): static
    {
        Assert::oneOf(
            $field,
            $this->availableFields,
            '"%s" is not an available filter.',
        );

        $filters = $this->filters;

        $filters[$field] = $value;

        return new static($filters);
    }

    #[\Override]
    public function toArray(): array
    {
        return $this->filters;
    }

    #[\Override]
    public function isTrue($value): bool
    {
        return true === $value || 'true' === $value;
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    protected function parseFilters(array $filters): array
    {
        return $filters;
    }

    protected function notEmpty($value): bool
    {
        return !(empty($value) && !\is_bool($value) && !\is_int($value) && '0' !== $value);
    }

    private function getFields(): array
    {
        $reflection = new \ReflectionClass(static::class);
        $constants = [];

        foreach ($reflection->getReflectionConstants() as $reflConstant) {
            if ($reflConstant->isPublic()) {
                $constants[$reflConstant->getName()] = $reflConstant->getValue();
            }
        }

        return $constants;
    }
}
