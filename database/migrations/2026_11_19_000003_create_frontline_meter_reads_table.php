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
        // it finds as it is, once the table carries the index this file creates.
        if (TableLookup::exists('frontline_meter_reads')) {
            $this->refuseATableWithoutItsIndex();

            return;
        }

        // How far the meter stream of each product and environment has been read: the id of the
        // last entry read, moved in the same transaction as the counts of the batches it held, and
        // the entries the job discarded because they were no meter batch it could read.
        Schema::create('frontline_meter_reads', function (Blueprint $table): void {
            $table->id();
            $table->string('product', 10);
            $table->string('environment', 4);
            // A stream entry id: milliseconds and a sequence number, each up to 20 digits.
            $table->string('position', 41);
            $table->unsignedBigInteger('discarded')->default(0);
            $table->string('discarded_reason', 255)->nullable();
            $table->dateTimeTz('discarded_at')->nullable();
            $table->dateTimeTz('read_at')->nullable();

            $table->unique(['product', 'environment'], $this->index('frontline_meter_reads_scope'));
        });
    }

    public function down(): void
    {
        // up() leaves a table it finds in place, so the table this rollback would drop can hold rows
        // an earlier run wrote. The rollback refuses to take them along.
        if (TableLookup::exists('frontline_meter_reads') && DB::table('frontline_meter_reads')->exists()) {
            throw new RuntimeException('Refusing to drop the frontline_meter_reads table while it holds rows. Delete them first if they can go.');
        }

        Schema::dropIfExists('frontline_meter_reads');
    }

    /**
     * Stops on a table found without the index this migration creates. MySQL and SQLite run no
     * schema change in a transaction, and Laravel creates the index in a statement of its own
     * after the table, so a migrate that stopped in between left the table without the index and
     * recorded nothing. Recording this migration over such a table would keep the index missing,
     * and without it a second row of what the index keeps unique can stand beside the first. The
     * index is read by its columns, since its name carries the table prefix on some connections.
     */
    private function refuseATableWithoutItsIndex(): void
    {
        if (! Schema::hasIndex(TableLookup::qualified('frontline_meter_reads'), ['product', 'environment'], 'unique')) {
            throw new RuntimeException('The frontline_meter_reads table stands without its unique index on product, environment, which this migration creates: a migrate stopped between the table and the index, or the table is not the one this package creates. Add the index and run migrate again, or drop the table if it holds no row.');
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
