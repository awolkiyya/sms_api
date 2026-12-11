<?php

namespace App\Modules\Auth\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuthUserResource extends JsonResource
{
    /**
     * Transform the administrator into an API response.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            // Administrator profile
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone_number' => $this->phone_number,

            // Account information
            'email_verified_at' => $this->email_verified_at,
            'created_at' => $this->created_at,

            // Assigned roles
            'roles' => $this->whenLoaded(
                'roles',
                fn () => $this->roles
                    ->pluck('name')
                    ->values()
            ),

            // Effective permissions from roles and direct assignments
            'permissions' => $this->when(
                $this->relationLoaded('roles')
                    || $this->relationLoaded('permissions'),
                fn () => $this->getAllPermissions()
                    ->pluck('name')
                    ->unique()
                    ->values()
            ),
        ];
    }
}
