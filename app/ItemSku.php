<?php

namespace App;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ItemSku
{
    public function reserve(int $categoryId, int $userId): array
    {
        return DB::transaction(function () use ($categoryId, $userId) {
            $category = DB::table('categories')->where('active', true)->find($categoryId);
            if (! $category) {
                throw ValidationException::withMessages(['category_id' => 'Select an active category.']);
            }

            $code = $this->nextCode($category->category_code);
            DB::table('item_sku_reservations')->where('expires_at', '<=', now())->delete();
            $id = (string) Str::uuid();
            DB::table('item_sku_reservations')->insert([
                'id' => $id, 'user_id' => $userId, 'category_id' => $categoryId, 'code' => $code,
                'expires_at' => now()->addDay(),
            ]);

            return ['code' => $code, 'reservation' => $id];
        }, 3);
    }

    public function findPreview(string $id, int $categoryId, int $userId): ?object
    {
        return $this->reservation($id, $categoryId, $userId)->first();
    }

    // The caller's catalog transaction holds the sequence lock through the item insert.
    public function insert(array $attributes, string $categoryCode, ?string $reservationId, int $userId): int
    {
        if ($reservationId === null && ($attributes['code'] ?? null) === null) {
            $attributes['code'] = $this->nextCode($categoryCode);
        } else {
            $this->sequence()->lockForUpdate()->first();
            if ($reservationId !== null) {
                $reservation = $this->reservation($reservationId, $attributes['category_id'], $userId)->lockForUpdate()->first();
                if (! $reservation || $reservation->code !== ($attributes['code'] ?? null)) {
                    throw ValidationException::withMessages(['code' => 'This SKU preview is no longer valid. Get a new preview before saving.']);
                }
            } elseif (DatabaseDialect::equal($this->activeReservations(),'code',$attributes['code'])->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages(['code' => 'This SKU is reserved. Enter a different custom SKU.']);
            }
        }

        try {
            $id = DB::table('items')->insertGetId($attributes);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'This item code / SKU is already in use.']);
        }
        if ($reservationId !== null) {
            DB::table('item_sku_reservations')->where('id', $reservationId)->delete();
        }

        return $id;
    }

    private function nextCode(string $categoryCode): string
    {
        $sequence = $this->sequence();
        do {
            if ($sequence->increment('last_number') !== 1) {
                throw new \RuntimeException('The item SKU sequence has not been initialized.');
            }
            $number = (clone $sequence)->value('last_number');
            $code = sprintf('DMC-%s-%06d', $categoryCode, $number);
        } while (
            DatabaseDialect::equal(DB::table('items'),'code',$code)->lockForUpdate()->first(['id'])
            || DatabaseDialect::equal($this->activeReservations(),'code',$code)->lockForUpdate()->first(['id'])
        );

        return $code;
    }

    private function sequence(): Builder
    {
        return DB::table('item_sku_sequences')->where('id', 1);
    }

    private function activeReservations(): Builder
    {
        return DB::table('item_sku_reservations')->where('expires_at', '>', now());
    }

    private function reservation(string $id, int $categoryId, int $userId): Builder
    {
        return $this->activeReservations()->where('id', $id)
            ->where('category_id', $categoryId)->where('user_id', $userId);
    }
}
