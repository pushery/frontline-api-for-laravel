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
        if (TableLookup::exists('frontline_sheets')) {
            $this->refuseATableWithoutItsIndex();

            return;
        }

        // The sheet last published under each name, with the digest of its content, so that a sheet
        // whose content did not change is not published again under a new sequence before its
        // renewal is due.
        Schema::create('frontline_sheets', function (Blueprint $table): void {
            $table->id();
            $table->string('product', 10);
            $table->string('environment', 4);
            // `product`, `keys`, or `keys:` and a tenant part of up to 32 characters.
            $table->string('name', 37);
            $table->unsignedBigInteger('sequence');
            // The SHA-256 of the sheet's content without its header, in hexadecimal.
            $table->string('digest', 64);
            $table->dateTimeTz('published_at');
            // The end of the sheet's lifetime, after which the gateways no longer count it.
            $table->dateTimeTz('expires_at');
            // A key sheet without keys that withdraws a scope the key source no longer names: it is
            // not renewed, and it is removed once it has expired.
            $table->boolean('withdrawn')->default(false);
            // The keys a key sheet lists, at most 100,000; null for the product sheet.
            $table->unsignedInteger('key_count')->nullable();
            // The last time the sheet could not go out anew, such as a key sheet larger than a gateway
            // loads, and why. The sheet recorded here stays in effect meanwhile, and the next
            // publication clears both.
            $table->dateTimeTz('refused_at')->nullable();
            $table->string('refused_reason', 500)->nullable();

            $table->unique(['product', 'environment', 'name'], $this->index('frontline_sheets_name'));
        });
    }

    public function down(): void
    {
        // up() leaves a table it finds in place, so the table this rollback would drop can hold rows
        // an earlier run wrote. The rollback refuses to take them along.
        if (TableLookup::exists('frontline_sheets') && DB::table('frontline_sheets')->exists()) {
            throw new RuntimeException('Refusing to drop the frontline_sheets table while it holds rows. Delete them first if they can go.');
        }

        Schema::dropIfExists('frontline_sheets');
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
        if (! Schema::hasIndex(TableLookup::qualified('frontline_sheets'), ['product', 'environment', 'name'], 'unique')) {
            throw new RuntimeException('The frontline_sheets table stands without its unique index on product, environment, name, which this migration creates: a migrate stopped between the table and the index, or the table is not the one this package creates. Add the index and run migrate again, or drop the table if it holds no row.');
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
