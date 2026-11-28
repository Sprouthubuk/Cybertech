<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $r)
    {
        $data = $r->validate([
            'first_name' => 'required|string|max:60',
            'last_name' => 'required|string|max:60',
            'username' => 'required|alpha_dash|min:3|max:24|unique:users,username',
            'email' => 'required|email|max:190|unique:users,email',
            'password' => 'required|string|min:8',
            'date_of_birth' => ['required', 'date_format:d/m/Y'],
            'marketing_opt_in' => 'boolean',
            'agree' => 'accepted',
        ], ['date_of_birth.date_format' => 'Enter your date of birth as DD/MM/YYYY.', 'agree.accepted' => 'Please confirm you are 18+ and accept the terms.']);

        $dob = Carbon::createFromFormat('d/m/Y', $data['date_of_birth'])->startOfDay();
        if ($dob->diffInYears(now()) < 18) throw ValidationException::withMessages(['date_of_birth' => 'You must be 18 or over to play.']);

        $user = User::create([
            'name' => $data['first_name'].' '.$data['last_name'],
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'username' => $data['username'],
            'email' => strtolower($data['email']),
            'password' => $data['password'],
            'date_of_birth' => $dob,
            'marketing_opt_in' => (bool) ($data['marketing_opt_in'] ?? false),
        ])->refresh();

        return response()->json(['token' => $user->createToken('web')->plainTextToken, 'user' => Present::user($user)], 201);
    }

    public function login(Request $r)
    {
        $data = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = User::query()->where('email', strtolower($data['email']))->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'Those details don\'t match an account.']);
        }
        return ['token' => $user->createToken('web')->plainTextToken, 'user' => Present::user($user)];
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()?->delete();
        return ['ok' => true];
    }

    public function me(Request $r)
    {
        return ['user' => Present::user($r->user())];
    }
}
