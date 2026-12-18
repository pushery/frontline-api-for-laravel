<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pushery\FrontlineApi\Support\TableLookup;

return new class extends Migration
{
    public function up(): void
    {
        // A copy of this file can run after the table exists: an application that publishes the
        // migrations once they have run from the package gets every file again under a new date,
        // and `migrate` takes each copy for a migration it has not run. The copy keeps the table it
        // finds, once the table carries the indexes this file creates, and only adds the keys the
        // counts prove and the table lacks, which also completes a run that stopped while it
        // recorded them.
        if (TableLookup::exists('frontline_meter_keys')) {
            $this->refuseATableWithoutItsIndexes();
        } else {
            // One row per key the gateway authenticated: its key sheet, its id, and the start of
            // the latest minute a request of the key was counted in with an outcome only an
            // authenticated request has. The meter job keeps the id of a key whose requests in a
            // round all failed while this table holds the key, so it never reads the counts of the
            // key for that, which grow with every minute the key is used.
            Schema::create('frontline_meter_keys', function (Blueprint $table): void {
                $table->id();
                $table->string('sheet', 37);
                $table->string('key_id', 12);
                $table->dateTimeTz('proven_at');

                $table->unique(['sheet', 'key_id'], $this->index('frontline_meter_keys_identity'));
                // The daily prune deletes the proofs older than the retention by this column.
                // Without the index, MySQL reads the whole table for it and holds every row it
                // read until the statement ends, while the meter job writes the same table.
                $table->index('proven_at', $this->index('frontline_meter_keys_proven'));
            });
        }

        $this->recordTheKeysTheCountsProve();
    }

    public function down(): void
    {
        // up() leaves a table it finds in place, so the table this rollback would drop can hold rows
        // an earlier run wrote. The rollback refuses to take them along.
        if (TableLookup::exists('frontline_meter_keys') && DB::table('frontline_meter_keys')->exists()) {
            throw new RuntimeException('Refusing to drop the frontline_meter_keys table while it holds rows. Delete them first if they can go.');
        }

        Schema::dropIfExists('frontline_meter_keys');
    }

    /**
     * Records every key the counts already show the gateway authenticated, with the latest minute
     * they show it in, so that a key keeps the proof its counts gave it before this table existed.
     * One query reads them, as a plain read that takes no lock on the counts, which the meter job
     * goes on writing while it runs, and the keys go in at most 500 rows per statement. A key the
     * table already holds keeps its row, since the meter job records keys as soon as the table
     * stands, which on MySQL, where creating a table commits at once, is before this runs.
     *
     * The outcomes are those of the meter batches of protocol 1: forwarded, to a backend that failed
     * as well, answered from the cache, or refused for an ability the key lacks, and in observe mode
     * one that would have been refused for that ability or for the capacity of the backend.
     */
    private function recordTheKeysTheCountsProve(): void
    {
        if (! TableLookup::exists('frontline_meter_counts')) {
            return;
        }

        $connection = Schema::getConnection();
        $rows = [];

        $proven = $connection->table('frontline_meter_counts')
            ->where('sheet', '<>', '')
            ->where('key_id', '<>', '')
            ->where(static fn (Builder $query): Builder => $query->whereIn('outcome', ['forwarded', 'cached', 'forbidden', 'backend_error'])
                ->orWhere(static fn (Builder $query): Builder => $query->where('outcome', 'would_refuse')->whereIn('reason', ['forbidden', 'overloaded'])))
            ->groupBy('sheet', 'key_id')
            ->select(['sheet', 'key_id'])
            ->selectRaw('max(minute) as proven_at')
            ->get();

        foreach ($proven as $row) {
            $sheet = $row->sheet ?? null;
            $keyId = $row->key_id ?? null;
            $provenAt = $row->proven_at ?? null;

            if (is_string($sheet) && is_string($keyId) && is_string($provenAt)) {
                $rows[] = ['sheet' => $sheet, 'key_id' => $keyId, 'proven_at' => $provenAt];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $connection->table('frontline_meter_keys')->insertOrIgnore($chunk);
        }
    }

    /**
     * Stops on a table found without an index this migration creates. MySQL and SQLite run no
     * schema change in a transaction, and Laravel creates each index in a statement of its own
     * after the table, so a migrate that stopped in between left the table without the index and
     * recorded nothing. Recording this migration over such a table would keep the index missing:
     * without the unique one a second row of a key can stand beside the first, and without the one
     * on proven_at the daily prune reads the whole table. The indexes are read by their columns,
     * since their names carry the table prefix on some connections.
     */
    private function refuseATableWithoutItsIndexes(): void
    {
        foreach ([
            [['sheet', 'key_id'], 'unique'],
            [['proven_at'], null],
        ] as [$columns, $type]) {
            if (! Schema::hasIndex(TableLookup::qualified('frontline_meter_keys'), $columns, $type)) {
                throw new RuntimeException(sprintf(
                    'The frontline_meter_keys table stands without its %s on %s, which this migration creates: a migrate stopped between the table and the index, or the table is not the one this package creates. Add the index and run migrate again, or drop the table if it holds no row.',
                    $type === 'unique' ? 'unique index' : 'index',
                    implode(', ', $columns),
                ));
            }
        }
    }

    /**
     * The name of an index of this package on the connection. PostgreSQL and SQLite allow an index
     * name once per schema, so there the name carries the table prefix where the connection
     * prefixes its indexes, as a name Laravel derives does: a second install under another prefix in
     * the same schema builds an index of its own. MySQL allows an index name once per table, and the
     * name stays as it is.
     */
    private function index(string $name): string
    {
        $connection = Schema::getConnection();

        return in_array($connection->getDriverName(), ['pgsql', 'sqlite'], true) && (bool) $connection->getConfig('prefix_indexes')
            ? $connection->getTablePrefix().$name
            : $name;
    }
};
