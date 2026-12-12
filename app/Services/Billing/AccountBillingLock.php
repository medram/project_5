<?php

namespace App\Services\Billing;

use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AccountBillingLock
{
    public function users(int ...$ids): void
    {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        foreach ($ids as $id) {
            DB::table('users')->where('id', $id)->update(['updated_at' => DB::raw('updated_at')]);
        }
    }

    public function workspace(Workspace $workspace, int ...$alsoLockUsers): Workspace
    {
        $ownerId = (int) $workspace->owner_id;
        $this->users($ownerId, ...$alsoLockUsers);
        $locked = Workspace::query()->lockForUpdate()->findOrFail($workspace->getKey());

        if ((int) $locked->owner_id !== $ownerId) {
            throw ValidationException::withMessages([
                'workspace' => 'Workspace ownership changed. Reload and try again.',
            ]);
        }

        return $locked;
    }
}
