<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Account-level income records, such as transfers, were stored with a null
 * symbol. MySQL never treats two nulls as equal in a unique key, so every
 * overlapping sync could store the same record again. Keep the first copy of
 * each and store an empty text, as the sync does from now on. The column then
 * refuses nulls: a worker that still runs the previous code during a deploy
 * fails and tries again after its restart, instead of adding new copies.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A null stored between the clean-up and the column change makes the
        // change fail, so both run again.
        retry(3, function (): void {
            $this->removeCopies();

            Schema::table('account_incomes', function (Blueprint $table): void {
                $table->string('symbol', 32)->default('')->comment('Empty for account-level records such as transfers.')->change();
            });
        }, 200);
    }

    public function down(): void
    {
        Schema::table('account_incomes', function (Blueprint $table): void {
            $table->string('symbol', 32)->nullable()->default(null)->comment('Null for account-level records such as transfers.')->change();
        });

        DB::table('account_incomes')->where('symbol', '')->update(['symbol' => null]);
    }

    private function removeCopies(): void
    {
        $firstCopies = DB::table('account_incomes')
            ->whereNull('symbol')
            ->groupBy('account_id', 'tran_id', 'income_type')
            ->havingRaw('COUNT(*) > 1')
            ->selectRaw('account_id, tran_id, income_type, MIN(id) AS first_id')
            ->get();

        foreach ($firstCopies as $copy) {
            DB::table('account_incomes')
                ->whereNull('symbol')
                ->where('account_id', $copy->account_id)
                ->where('tran_id', $copy->tran_id)
                ->where('income_type', $copy->income_type)
                ->where('id', '>', $copy->first_id)
                ->delete();
        }

        // The sync may have stored the empty-text form already.
        DB::table('account_incomes as old')
            ->join('account_incomes as new', function ($join): void {
                $join->on('new.account_id', '=', 'old.account_id')
                    ->on('new.tran_id', '=', 'old.tran_id')
                    ->on('new.income_type', '=', 'old.income_type')
                    ->where('new.symbol', '');
            })
            ->whereNull('old.symbol')
            ->pluck('old.id')
            ->chunk(500)
            ->each(fn ($ids) => DB::table('account_incomes')->whereIn('id', $ids)->delete());

        DB::table('account_incomes')->whereNull('symbol')->update(['symbol' => '']);
    }
};
