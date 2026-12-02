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
        if (TableLookup::exists('frontline_sequences')) {
            $this->refuseATableWithoutItsIndex();

            return;
        }

        // One counter per product and environment, which every signed message the package publishes
        // takes its sequence from. It lives in the application's database, so a store that was
        // emptied cannot reset it.
        Schema::create('frontline_sequences', function (Blueprint $table): void {
            $table->id();
            $table->string('product', 10);
            $table->string('environment', 4);
            $table->unsignedBigInteger('sequence');
            $table->dateTimeTz('updated_at');

            $table->unique(['product', 'environment'], $this->index('frontline_sequences_scope'));
        });
    }

    public function down(): void
    {
        // up() leaves a table it finds in place, so the table this rollback would drop can hold rows
        // an earlier run wrote. The rollback refuses to take them along.
        if (TableLookup::exists('frontline_sequences') && DB::table('frontline_sequences')->exists()) {
            throw new RuntimeException('Refusing to drop the frontline_sequences table while it holds rows. Delete them first if they can go.');
        }

        Schema::dropIfExists('frontline_sequences');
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
        if (! Schema::hasIndex(TableLookup::qualified('frontline_sequences'), ['product', 'environment'], 'unique')) {
            throw new RuntimeException('The frontline_sequences table stands without its unique index on product, environment, which this migration creates: a migrate stopped between the table and the index, or the table is not the one this package creates. Add the index and run migrate again, or drop the table if it holds no row.');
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
