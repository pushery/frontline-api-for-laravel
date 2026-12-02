<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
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
        // and `migrate` takes each copy for a migration it has not run. The copy leaves the table
        // it finds as it is, once the table carries the indexes this file creates.
        if (TableLookup::exists('frontline_meter_counts')) {
            $this->refuseATableWithoutItsIndexes();

            return;
        }

        Schema::create('frontline_meter_counts', function (Blueprint $table): void {
            $table->id();
            // The start of the minute the requests arrived in: timestamptz on PostgreSQL, and
            // DATETIME on MySQL, which unlike TIMESTAMP holds times past 2038.
            $table->dateTimeTz('minute');
            // A value the gateway reports as missing is an empty string, never NULL, so that these
            // columns identify a row on every engine: in a unique index, MySQL and SQLite take two
            // NULLs for different values, and so does PostgreSQL unless the index says
            // `NULLS NOT DISTINCT`, which only version 15 and later know.
            $table->string('sheet', 37)->default('');
            $table->string('key_id', 12)->default('');
            $table->string('route', 128)->default('');
            // An operation's name tells upper from lower case, and MySQL's default collation does
            // not, so the column compares its bytes on every engine.
            $table->string('operation', 128)->default('')->collation(['mysql' => 'utf8mb4_bin', 'pgsql' => 'C'][Schema::getConnection()->getDriverName()] ?? 'BINARY');
            $table->string('outcome', 16);
            $table->string('status_class', 3)->default('');
            $table->string('duration', 9)->default('');
            $table->string('reason', 16)->default('');
            $table->unsignedBigInteger('count');

            // Named, because the derived names exceed the 64 characters MySQL allows.
            $table->unique(['minute', 'sheet', 'key_id', 'route', 'operation', 'outcome', 'status_class', 'duration', 'reason'], $this->index('frontline_meter_counts_identity'));
            $table->index(['sheet', 'key_id', 'minute'], $this->index('frontline_meter_counts_by_key'));
            $table->index(['route', 'minute'], $this->index('frontline_meter_counts_by_route'));
        });
    }

    public function down(): void
    {
        // up() leaves a table it finds in place, so the table this rollback would drop can hold rows
        // an earlier run wrote. The rollback refuses to take them along.
        if (TableLookup::exists('frontline_meter_counts') && DB::table('frontline_meter_counts')->exists()) {
            throw new RuntimeException('Refusing to drop the frontline_meter_counts table while it holds rows. Delete them first if they can go.');
        }

        Schema::dropIfExists('frontline_meter_counts');
    }

    /**
     * Stops on a table found without an index this migration creates. MySQL and SQLite run no
     * schema change in a transaction, and Laravel creates each index in a statement of its own
     * after the table, so a migrate that stopped in between left the table without the index and
     * recorded nothing. Recording this migration over such a table would keep the index missing,
     * and without the unique one an upsert finds no row to add its count to. The indexes are read
     * by their columns, since their names carry the table prefix on some connections.
     */
    private function refuseATableWithoutItsIndexes(): void
    {
        foreach ([
            [['minute', 'sheet', 'key_id', 'route', 'operation', 'outcome', 'status_class', 'duration', 'reason'], 'unique'],
            [['sheet', 'key_id', 'minute'], null],
            [['route', 'minute'], null],
        ] as [$columns, $type]) {
            if (! Schema::hasIndex(TableLookup::qualified('frontline_meter_counts'), $columns, $type)) {
                throw new RuntimeException(sprintf(
                    'The frontline_meter_counts table stands without its %s on %s, which this migration creates: a migrate stopped between the table and the index, or the table is not the one this package creates. Add the index and run migrate again, or drop the table if it holds no row.',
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
