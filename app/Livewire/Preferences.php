<?php

namespace App\Livewire;

use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Interface preferences: theme mode, accent colour, density, sidebar default
 * and font size. The page previews every change on <html> straight away
 * (Alpine) and stores the values in users.preferences on Save.
 */
#[Layout('layouts.app')]
class Preferences extends Component
{
    public string $theme = 'light';

    public string $accent = 'green';

    public string $density = 'comfortable';

    public string $sidebar = 'expanded';

    public string $font = 'default';

    /** Menu items to show (Preferences > Menu); the rest are hidden from the sidebar. */
    public array $menuItems = [];

    public function mount(): void
    {
        /** @var User $user */
        $user = auth()->user();

        $this->fill($user->interfacePreferences());
        $this->menuItems = array_values(array_diff(array_keys(\App\Support\Navigation::HIDEABLE), \App\Support\Navigation::hiddenFor($user)));
    }

    /** Save which menu items show in the sidebar. */
    public function saveMenu(): void
    {
        $shown = array_values(array_intersect(array_map('strval', $this->menuItems), array_keys(\App\Support\Navigation::HIDEABLE)));

        /** @var User $user */
        $user = auth()->user();
        $user->forceFill([
            'preferences' => array_merge($user->preferences ?? [], [
                'hidden_nav' => array_values(array_diff(array_keys(\App\Support\Navigation::HIDEABLE), $shown)),
            ]),
        ])->save();

        session()->flash('success', __('Your menu has been saved.'));
        $this->redirectRoute('preferences');
    }

    /** Go back to the menu suggested for the user's role. */
    public function resetMenu(): void
    {
        /** @var User $user */
        $user = auth()->user();
        $preferences = $user->preferences ?? [];
        unset($preferences['hidden_nav']);
        $user->forceFill(['preferences' => $preferences])->save();

        session()->flash('success', __('The menu suggested for your role is back.'));
        $this->redirectRoute('preferences');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        $rules = [];

        foreach (User::INTERFACE_PREFERENCES as $key => $values) {
            $rules[$key] = ['required', 'string', Rule::in($values)];
        }

        return $rules;
    }

    public function save(): void
    {
        $validated = $this->validate();

        /** @var User $user */
        $user = auth()->user();
        $user->forceFill([
            'preferences' => array_merge($user->preferences ?? [], $validated),
        ])->save();

        session()->flash('success', __('Your preferences have been saved.'));

        $this->redirectRoute('preferences');
    }

    /** Put every setting back to its default (previewed, saved on Save). */
    public function restoreDefaults(): void
    {
        $this->resetValidation();

        $defaults = [];

        foreach (User::INTERFACE_PREFERENCES as $key => $values) {
            $defaults[$key] = $values[0];
        }

        $this->fill($defaults);
        $this->dispatch('preferences-preview', preferences: $defaults);
    }

    public function render()
    {
        return view('livewire.preferences', [
            'accents' => [
                'green' => __('Green'),
                'blue' => __('Blue'),
                'indigo' => __('Indigo'),
                'purple' => __('Purple'),
                'teal' => __('Teal'),
                'orange' => __('Orange'),
                'rose' => __('Rose'),
            ],
        ])->title(__('Preferences'));
    }
}
