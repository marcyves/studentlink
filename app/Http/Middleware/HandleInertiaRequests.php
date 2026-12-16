<?php

namespace App\Http\Middleware;

use App\Enums\InterfaceLocale;
use App\Support\UploadLimit;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'role' => $request->user()->role->value,
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'add_group_project_id' => fn () => $request->session()->get('add_group_project_id'),
            ],
            'maxUploadMegabytes' => fn () => UploadLimit::megabytes(),
            'locale' => fn () => app()->getLocale(),
            'locales' => fn () => $request->user()?->isProfessor()
                ? InterfaceLocale::options()
                : [],
            'translations' => fn () => $this->translations(),
            'copyright' => fn () => $this->copyright(),
        ];
    }

    private function copyright(): ?string
    {
        if (app()->getLocale() !== InterfaceLocale::French->value) {
            return null;
        }

        return '© 2026 - Marc Augier version : '.config('studentlink.version');
    }

    /**
     * French strings in the interface are the source keys.
     *
     * @return array<string, string>
     */
    private function translations(): array
    {
        $locale = app()->getLocale();

        if ($locale === InterfaceLocale::French->value) {
            return [];
        }

        $path = lang_path($locale.'.json');

        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }
}
