<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ProfileController extends Controller
{
    public function edit()
    {
        $user = Auth::user();
        return view('profile.edit', [
            'title'   => 'My Profile',
            'heading' => 'My Profile',
            'user'    => $user,
            // Spec 391: the person's Gmail (masked) and whether Google sign-in is set up for the link buttons.
            'gmail'   => \App\Services\GoogleSignIn\GmailLinks::stateOf((int) $user->id),
            'googleOn' => \App\Services\GoogleSignIn\GoogleSignIn::configured(),
        ]);
    }

    public function update(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $user->name = $validated['name'];
        $user->save();

        return back()->with('status', 'Profile updated successfully.');
    }
}
