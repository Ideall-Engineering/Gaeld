<?php

namespace App\Domains\Projects\Support;

/**
 * Who bears a purchase (spec 014): nobody yet (open), a job, a person,
 * everyone (general), or several of them (split). Written as a short
 * string for forms and the API: "open", "general", "split", "job:12",
 * "person:<uuid>".
 */
final readonly class Carrier
{
    public const OPEN = 'open';

    public const JOB = 'job';

    public const PERSON = 'person';

    public const GENERAL = 'general';

    public const SPLIT = 'split';

    private function __construct(
        public string $type,
        public int|string|null $id = null,
    ) {}

    public static function open(): self
    {
        return new self(self::OPEN);
    }

    public static function general(): self
    {
        return new self(self::GENERAL);
    }

    public static function split(): self
    {
        return new self(self::SPLIT);
    }

    public static function job(int $id): self
    {
        return new self(self::JOB, $id);
    }

    public static function person(string $id): self
    {
        return new self(self::PERSON, $id);
    }

    /** The carrier a string names, or null when it names none. */
    public static function parse(string $value): ?self
    {
        if (in_array($value, [self::OPEN, self::GENERAL, self::SPLIT], true)) {
            return new self($value);
        }
        if (preg_match('/^job:([1-9]\d{0,17})$/', $value, $m) === 1) {
            return self::job((int) $m[1]);
        }
        if (preg_match('/^person:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i', $value, $m) === 1) {
            return self::person(strtolower($m[1]));
        }

        return null;
    }

    public function value(): string
    {
        return $this->id === null ? $this->type : "{$this->type}:{$this->id}";
    }

    public function equals(self $other): bool
    {
        return $this->value() === $other->value();
    }

    public function is(string $type): bool
    {
        return $this->type === $type;
    }
}
