<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\SchemaFields;
use App\Models\User;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

/**
 * Inviting a team member is for administrators only: a manager holding
 * access_setting could otherwise mint staff accounts.
 */
class CreateTeamMember extends \Shopper\Livewire\SlideOvers\CreateTeamMember
{
    public function mount(): void
    {
        parent::mount();
        $this->ensureAdministrator();
    }

    public function store(): void
    {
        $this->authorize('access_setting');
        $this->ensureAdministrator();

        $data = $this->form->getState();
        $data['email'] = User::normalizeEmail((string) ($data['email'] ?? ''));

        $this->validate([
            'data.email' => ['required', 'email', 'max:255'],
            'data.password' => ['required', 'string', Password::default()],
        ]);

        if (User::emailTaken($data['email'])) {
            Notification::make()
                ->title('Email sudah terdaftar.')
                ->danger()
                ->send();

            return;
        }

        /** @var Role $role */
        $role = Role::findById((int) $data['role_id']);

        if ($role->name === (string) config('shopper.admin.roles.user')) {
            Notification::make()
                ->title('Peran pelanggan tidak dapat diberikan kepada anggota tim.')
                ->danger()
                ->send();

            return;
        }

        $userModel = config('auth.providers.users.model');
        $user = $userModel::query()->create([
            'email' => $data['email'],
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'password' => Hash::make((string) $data['password']),
            'phone_number' => $data['phone_number'] ?? null,
            'gender' => $data['gender'] ?? null,
            'email_verified_at' => now()->toDateTimeString(),
        ]);

        $user->assignRole([$role->name]);

        $this->dispatch('teamUpdate');

        if (! empty($data['send_mail'])) {
            $user->sendEmailVerificationNotification();
        }

        Notification::make()
            ->title(__('shopper::notifications.users_roles.admin_added'))
            ->success()
            ->send();

        $this->closePanel();
    }

    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        foreach (SchemaFields::named($schema, 'password') as $field) {
            foreach ($field->getHintActions() as $generate) {
                $generate->color('primary');
            }
        }

        $roleField = SchemaFields::named($schema, 'role_id')[0] ?? null;

        if ($roleField instanceof Radio) {
            $roleField->options(
                Role::query()
                    ->where('name', '<>', config('shopper.admin.roles.user'))
                    ->get(['id', 'name', 'display_name'])
                    ->mapWithKeys(static fn (Role $role): array => [
                        $role->id => filled($role->display_name)
                            ? (string) $role->display_name
                            : ucwords(str_replace(['_', '-'], ' ', (string) $role->name)),
                    ])
                    ->all()
            );
        }

        return $schema;
    }

    private function ensureAdministrator(): void
    {
        abort_unless((bool) shopper()->auth()->user()?->isAdmin(), 403);
    }
}
