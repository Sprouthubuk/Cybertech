<?php

namespace App\Services;

use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class WalletService
{
    /** Positive amount credits the wallet, negative debits it. Always call inside or outside a transaction safely. */
    public function adjust(User $user, int $amountPence, string $type, string $description, ?Model $source = null): WalletTransaction
    {
        return DB::transaction(function () use ($user, $amountPence, $type, $description, $source) {
            $fresh = User::query()->lockForUpdate()->findOrFail($user->id);
            $new = $fresh->wallet_pence + $amountPence;
            if ($new < 0) throw new RuntimeException('Insufficient site credit.');
            $fresh->forceFill(['wallet_pence' => $new])->save();
            $user->wallet_pence = $new;

            return WalletTransaction::create([
                'user_id' => $user->id,
                'amount_pence' => $amountPence,
                'balance_after_pence' => $new,
                'type' => $type,
                'description' => $description,
                'source_type' => $source ? $source::class : null,
                'source_id' => $source?->getKey(),
            ]);
        });
    }
}
