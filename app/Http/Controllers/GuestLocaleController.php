<?php

namespace App\Http\Controllers;

use App\Enums\InterfaceLocale;
use App\Support\InterfaceLocaleResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GuestLocaleController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'locale' => ['required', Rule::enum(InterfaceLocale::class)],
        ]);

        $request->session()->put(
            InterfaceLocaleResolver::GUEST_SESSION_KEY,
            $validated['locale'],
        );

        return back();
    }
}
