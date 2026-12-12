<?php

namespace App\Http\Requests;

use App\Services\Workspaces\WorkspaceContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

abstract class BillingRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        return Gate::forUser($user)->allows('manageBilling', app(WorkspaceContext::class)->currentFor($user));
    }
}
