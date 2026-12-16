<?php

namespace App\Services\Commercial;

/**
 * Who is acting on a financial adjustment, and what they are allowed to do.
 *
 * The whole point of this value object is that the approval rules never depend on which guard happens to be
 * authenticated when the code runs. A scheduler, a webhook and an admin request can all hand the same service a
 * concrete answer to "may this person approve?", and an automated actor gets no approval right at all: a job can
 * carry an adjustment through the states a human already approved, but it can never approve one itself.
 */
final class AdjustmentActor
{
    /**
     * @param array<int, string> $permissions the permission names this actor holds
     */
    private function __construct(
        public readonly int $id,
        public readonly string $label,
        private readonly array $permissions = [],
        public readonly bool $automated = false,
    ) {
    }

    /** @param array<int, string> $permissions */
    public static function of(int $id, array $permissions = [], string $label = 'admin'): self
    {
        return new self($id, $label, array_values($permissions));
    }

    /**
     * Read the actor from a logged-in admin. Spatie's can() is the only source of truth, so an object that cannot
     * answer it (or no admin at all) resolves to an actor holding nothing: approval fails closed rather than
     * assuming that whatever is authenticated is entitled.
     *
     * @param object|null $admin
     * @param array<int, string> $names the permissions worth resolving
     */
    public static function admin(?object $admin, array $names = []): self
    {
        if ($admin === null || !method_exists($admin, 'can')) {
            return self::system();
        }

        $held = array_values(array_filter($names, fn (string $name) => (bool) $admin->can($name)));

        return new self((int) ($admin->id ?? 0), 'admin', $held);
    }

    /** A command, queue job or webhook. It can process what a human approved and nothing more. */
    public static function system(string $label = 'system'): self
    {
        return new self(0, $label, [], true);
    }

    public function may(string $permission): bool
    {
        return !$this->automated && in_array($permission, $this->permissions, true);
    }

    /** True when this actor is a real person who can be held responsible for an approval. */
    public function isPerson(): bool
    {
        return !$this->automated && $this->id > 0;
    }
}
