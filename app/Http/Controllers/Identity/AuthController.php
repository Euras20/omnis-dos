<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\PasswordAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AuthController extends Controller
{
    public function setPassword(Request $request, PasswordAuth $auth): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $result = $auth->setPassword($data['token'], $data['password']);

        return response()->json($result);
    }

    public function verifyOtp(Request $request, PasswordAuth $auth): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'otp' => ['required', 'string', 'size:6'],
        ]);

        $result = $auth->verifyOtp($data['email'], $data['otp']);

        return response()->json($result);
    }

    public function login(Request $request, PasswordAuth $auth): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $result = $auth->login($data['email'], $data['password']);

        return response()->json($result);
    }

    public function resendOtp(Request $request, PasswordAuth $auth): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $result = $auth->resendOtp($data['email']);

        return response()->json($result);
    }
}
