<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EmploymentLetterController extends Controller
{
    public const DRIVER_ID = '01a1bc9f-82fa-70f5-be2c-37ac14a54d3e';

    public const FILE = 'contracts/AFRIGIG_PAYHUB_Employment_Contract_Odhiambo_Ishmael_Ochieng.pdf';

    public function show(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        $isDriver = (string) $user->id === self::DRIVER_ID;
        $isAdmin = method_exists($user, 'hasAccessTier') && ($user->hasAccessTier('director') || $user->hasAccessTier('manager'));
        if (! $isDriver && ! $isAdmin) {
            return response()->json(['success' => false, 'message' => 'This employment letter is not issued to this account.'], 403);
        }

        $path = base_path('resources/'.self::FILE);
        if (! is_file($path)) {
            return response()->json(['success' => false, 'message' => 'Employment letter file is not on the server.'], 404);
        }

        return response()->download($path, 'AFRIGIG_PAYHUB_Employment_Contract_Odhiambo_Ishmael_Ochieng.pdf', [
            'Content-Type' => 'application/pdf',
        ]);
    }
}
