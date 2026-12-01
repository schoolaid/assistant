<?php

namespace SchoolAid\Assistant\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use SchoolAid\Assistant\Contracts\AttachmentGate;

/**
 * The package's default `AttachmentGate`: nobody is the platform's and nobody has the permission to
 * attach. An app that does not bind its own keeps attachments off, never open: even with the global
 * switch and a workspace's switch on, `AssistantAttachmentAccess::denialFor()` answers
 * `permission_denied`.
 *
 * The package's own file (kept in `overrides/`, the sync copies it into `src/`): MarketAid binds its
 * gates by place and has no default.
 */
final class DenyAllAttachmentGate implements AttachmentGate
{
    public function isPlatformStaff(Authenticatable $user): bool
    {
        return false;
    }

    public function hasAttachPermission(Authenticatable $user): bool
    {
        return false;
    }

    /**
     * @param  list<int|string>  $userIds
     * @return list<int|string>
     */
    public function platformStaffIds(array $userIds): array
    {
        return [];
    }
}
