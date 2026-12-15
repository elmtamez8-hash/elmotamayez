<?php

declare(strict_types=1);

namespace App\Shared\Support;

use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Scopes\WorkspaceScope;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Spatie\Permission\PermissionRegistrar;

/**
 * Resolves the "current workspace" for the authenticated user.
 *
 * The current workspace is stored in the session (SPA cookie auth) and is used by
 * the global {@see WorkspaceScope} to filter every tenant-scoped
 * query, and by spatie/permission (team mode) to scope roles/permissions.
 */
class WorkspaceContext
{
    private const SESSION_KEY = 'workspace_id';

    /**
     * Whose choice the session key is.
     *
     * ⛔ THE SESSION IS THE BROWSER'S, NOT THE ACCOUNT'S. The API authenticates by
     * bearer token, but same-origin requests carry the session cookie too
     * (`config/sanctum.php`), and a bearer sign-out ends the token and leaves
     * the session alone. So one person switched to workspace X, signed out, the
     * next person signed in on the same browser — and resolved X, a workspace
     * they may not belong to, with no switch ever made. The key is honoured only
     * for the user who wrote it; anyone else falls back to their own column.
     */
    private const SESSION_OWNER_KEY = 'workspace_user_id';

    private ?int $resolvedId = null;

    private bool $resolved = false;

    /**
     * Resolve and return the current workspace id, or null when operating globally
     * (Super Admin with no workspace selected).
     */
    public function id(): ?int
    {
        if ($this->resolved) {
            return $this->resolvedId;
        }

        $this->resolved = true;

        $user = $this->user();

        if ($user === null) {
            return $this->resolvedId = null;
        }

        // Super Admins may operate globally (no current workspace) unless one is set.
        $fromSession = $this->sessionValue($user);
        if ($fromSession !== null) {
            return $this->resolvedId = $fromSession;
        }

        // Fall back to the user's last-used workspace, if any.
        $lastUsed = $user instanceof Model ? $user->getAttribute('last_workspace_id') : null;
        if ($lastUsed !== null) {
            return $this->resolvedId = (int) $lastUsed;
        }

        return $this->resolvedId = null;
    }

    /**
     * Return the current Workspace model instance, or null.
     */
    public function current(): ?Workspace
    {
        $id = $this->id();

        if ($id === null) {
            return null;
        }

        return Workspace::query()->find($id);
    }

    /**
     * A workspace's `{uuid, name}`, read once per id for the life of this context.
     *
     * `RefuseStaleWorkspace` reads the resolved workspace's uuid on every staff
     * request, and `/auth/me` then named the same row again — two reads of one
     * row in one request. This keeps the last answer, KEYED BY THE ID it was
     * asked for, so a change of id (`set()`, `forWorkspace()`, `withoutScope()`)
     * misses by construction and none of those paths has a reset to forget.
     *
     * ⚠️ ONE ENTRY, NEVER A MISS. The context is an application-wide singleton
     * and a queue worker's outlives the job, so this holds only the latest id
     * (replaced, not accumulated) and a null answer — a deleted workspace — is
     * never remembered. Its readers are HTTP-only; a job that needs a workspace
     * reads its own row.
     *
     * @return array{uuid: string, name: string}|null
     */
    public function summaryOf(int $id): ?array
    {
        if ($this->summary !== null && array_key_exists($id, $this->summary)) {
            return $this->summary[$id];
        }

        $workspace = Workspace::query()->whereKey($id)->first(['uuid', 'name']);

        if ($workspace === null) {
            return null;
        }

        $pair = ['uuid' => (string) $workspace->uuid, 'name' => (string) $workspace->name];
        $this->summary = [$id => $pair];

        return $pair;
    }

    /** @var array<int, array{uuid: string, name: string}>|null */
    private ?array $summary = null;

    /**
     * Persist the current workspace for the authenticated user.
     */
    public function set(Workspace $workspace): void
    {
        $this->resolvedId = $workspace->getKey();
        $this->resolved = true;

        $user = $this->user();

        Session::put(self::SESSION_KEY, $workspace->getKey());
        Session::put(self::SESSION_OWNER_KEY, $user?->getAuthIdentifier());

        if ($user instanceof Model && $user->getAttribute('last_workspace_id') !== $workspace->getKey()) {
            $user->forceFill(['last_workspace_id' => $workspace->getKey()])->save();
        }

        // Sync spatie's team id so permission checks use the new workspace.
        app(PermissionRegistrar::class)->setPermissionsTeamId($workspace->getKey());
    }

    /**
     * Forget the current workspace (operate globally).
     */
    public function forget(): void
    {
        $this->resolvedId = null;
        $this->resolved = true;

        Session::forget([self::SESSION_KEY, self::SESSION_OWNER_KEY]);
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    }

    /**
     * Execute a callback with the given workspace as the current one, restoring the
     * previous context (and spatie team id) afterwards.
     *
     * Use this instead of {@see set()} in queued jobs, listeners and console commands:
     * the context is an application-wide singleton, so an unrestored set() leaks the
     * workspace into whatever the same worker process handles next.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function forWorkspace(Workspace|int $workspace, callable $callback): mixed
    {
        $id = $workspace instanceof Workspace ? (int) $workspace->getKey() : $workspace;

        $previousId = $this->resolvedId;
        $previousResolved = $this->resolved;

        $registrar = app(PermissionRegistrar::class);
        $previousTeam = $registrar->getPermissionsTeamId();

        $this->resolvedId = $id;
        $this->resolved = true;
        $registrar->setPermissionsTeamId($id);

        try {
            return $callback();
        } finally {
            $this->resolvedId = $previousId;
            $this->resolved = $previousResolved;
            $registrar->setPermissionsTeamId($previousTeam);
        }
    }

    /**
     * Execute a callback while bypassing the workspace global scope.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withoutScope(callable $callback): mixed
    {
        $previous = $this->resolvedId;
        $previousResolved = $this->resolved;

        $this->resolvedId = null;
        $this->resolved = true;

        try {
            return $callback();
        } finally {
            $this->resolvedId = $previous;
            $this->resolved = $previousResolved;
        }
    }

    public function isSuperAdmin(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        // Super Admin is a platform-level flag (not a tenant role). Super Admins
        // bypass the workspace global scope and operate across all workspaces.
        return (bool) ($user->getAttribute('is_super_admin') ?? false);
    }

    private function user(): ?Authenticatable
    {
        return Auth::user();
    }

    private function sessionValue(Authenticatable $user): ?int
    {
        if (! Session::isStarted()) {
            return null;
        }

        // Another account's choice on this browser is not this account's context
        // — see SESSION_OWNER_KEY. A key written before the owner was recorded
        // is dropped too; the column `set()` also wrote answers instead.
        $owner = Session::get(self::SESSION_OWNER_KEY);
        if ($owner === null || (string) $owner !== (string) $user->getAuthIdentifier()) {
            return null;
        }

        $value = Session::get(self::SESSION_KEY);

        return $value !== null ? (int) $value : null;
    }
}
