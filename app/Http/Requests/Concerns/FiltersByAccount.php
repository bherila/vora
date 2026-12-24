<?php

namespace App\Http\Requests\Concerns;

use App\Models\User;

/**
 * An admin list's optional account filter, named by its query parameter
 * (`?user_id=N`). Deleted accounts can be named too: their records remain.
 */
trait FiltersByAccount
{
    /** @return list<string> */
    protected function accountRules(): array
    {
        // At most the largest ID a browser can hold exactly.
        return ['sometimes', 'nullable', 'integer', 'min:1', 'max:9007199254740991'];
    }

    public function accountId(string $key = 'user_id'): ?int
    {
        $id = $this->validated($key);

        return $id === null ? null : (int) $id;
    }

    /**
     * The account the list is narrowed to, so the page can name it.
     *
     * @return array{id: int, name: string}|null Null without a filter, or when the account is gone.
     */
    public function account(string $key = 'user_id'): ?array
    {
        $id = $this->accountId($key);
        $user = $id === null ? null : User::withTrashed()->find($id, ['id', 'name', 'display_name']);

        return $user === null ? null : ['id' => $user->id, 'name' => $user->display_name ?: $user->name];
    }
}
