<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('billing_groups')) {
            Schema::create('billing_groups', function (Blueprint $table) {
                $table->id();
                $table->string('code', 30)->unique();
                $table->string('name', 120);
                $table->decimal('monthly_fee', 15, 2)->default(0);
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();
                $table->index(['is_active', 'name'], 'billing_groups_active_name_idx');
            });
        }

        if (! Schema::hasTable('billing_group_units')) {
            Schema::create('billing_group_units', function (Blueprint $table) {
                $table->id();
                $table->foreignId('billing_group_id')->constrained('billing_groups')->restrictOnDelete();
                $table->string('unit_id', 5);
                $table->date('effective_from');
                $table->date('effective_until')->nullable();
                $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->foreign('unit_id')->references('id')->on('units')->restrictOnDelete();
                $table->index(['unit_id', 'effective_from', 'effective_until'], 'billing_group_units_unit_period_idx');
                $table->index(['billing_group_id', 'effective_from', 'effective_until'], 'billing_group_units_group_period_idx');
            });
        } else {
            $this->addIndexIfMissing('billing_group_units', ['unit_id', 'effective_from', 'effective_until'], 'billing_group_units_unit_period_idx');
            $this->addIndexIfMissing('billing_group_units', ['billing_group_id', 'effective_from', 'effective_until'], 'billing_group_units_group_period_idx');
        }

        if (! Schema::hasTable('billing_group_rate_histories')) {
            Schema::create('billing_group_rate_histories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('billing_group_id')->constrained('billing_groups')->restrictOnDelete();
                $table->decimal('old_fee', 15, 2)->nullable();
                $table->decimal('new_fee', 15, 2);
                $table->date('effective_from');
                $table->text('reason');
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['billing_group_id', 'effective_from'], 'billing_group_rate_period_idx');
            });
        }

        Schema::table('billings', function (Blueprint $table) {
            if (! Schema::hasColumn('billings', 'billing_group_id')) {
                $table->unsignedBigInteger('billing_group_id')->nullable();
            }
            if (! Schema::hasColumn('billings', 'rate_source')) {
                $table->string('rate_source', 20)->nullable();
            }
            if (! Schema::hasColumn('billings', 'base_fee')) {
                $table->decimal('base_fee', 15, 2)->nullable();
            }
            if (! Schema::hasColumn('billings', 'applied_fee')) {
                $table->decimal('applied_fee', 15, 2)->nullable();
            }
            if (! Schema::hasColumn('billings', 'rate_snapshot')) {
                $table->json('rate_snapshot')->nullable();
            }
        });

        $this->addForeignKeyIfMissing('billings', 'billing_group_id', 'billing_groups', 'billing_group_id_fk', 'null');
        $this->addIndexIfMissing('billings', ['billing_group_id', 'year', 'month'], 'billings_group_period_idx');
    }

    public function down(): void
    {
        Schema::table('billings', function (Blueprint $table) {
            if (Schema::hasColumn('billings', 'billing_group_id')) {
                $this->dropIndexIfPresent('billings', 'billings_group_period_idx');
                $this->dropForeignKeyIfPresent('billings', 'billing_group_id_fk');
                $table->dropColumn('billing_group_id');
            }
            $table->dropColumn(['rate_source', 'base_fee', 'applied_fee', 'rate_snapshot']);
        });

        Schema::dropIfExists('billing_group_rate_histories');
        Schema::dropIfExists('billing_group_units');
        Schema::dropIfExists('billing_groups');
    }

    private function addIndexIfMissing(string $tableName, array $columns, string $indexName): void
    {
        $exists = collect(Schema::getIndexes($tableName))->contains(
            fn (array $index) => $index['columns'] === $columns
        );

        if (! $exists) {
            Schema::table($tableName, fn (Blueprint $table) => $table->index($columns, $indexName));
        }
    }

    private function addForeignKeyIfMissing(string $tableName, string $column, string $referencedTable, string $foreignKeyName, string $deleteAction): void
    {
        $exists = collect(Schema::getForeignKeys($tableName))->contains(
            fn (array $foreignKey) => $foreignKey['columns'] === [$column]
        );

        if (! $exists) {
            Schema::table($tableName, function (Blueprint $table) use ($column, $referencedTable, $foreignKeyName, $deleteAction) {
                $foreign = $table->foreign($column, $foreignKeyName)->references('id')->on($referencedTable);
                $deleteAction === 'null' ? $foreign->nullOnDelete() : $foreign->restrictOnDelete();
            });
        }
    }

    private function dropIndexIfPresent(string $tableName, string $indexName): void
    {
        if (collect(Schema::getIndexes($tableName))->contains(fn (array $index) => $index['name'] === $indexName)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->dropIndex($indexName));
        }
    }

    private function dropForeignKeyIfPresent(string $tableName, string $foreignKeyName): void
    {
        if (collect(Schema::getForeignKeys($tableName))->contains(fn (array $foreignKey) => $foreignKey['name'] === $foreignKeyName)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->dropForeign($foreignKeyName));
        }
    }
};