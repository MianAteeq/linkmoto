<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $repairBusinessSubscriptions = Schema::hasTable('business_subscriptions');
        $this->createIfMissing('commercial_products', function (Blueprint $table) {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('icon')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();
        });
        $this->createIfMissing('commercial_features', function (Blueprint $table) {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('category');
            $table->string('application');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        $this->createIfMissing('commercial_subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->char('currency', 3)->default('GBP');
            $table->string('billing_interval')->default('month');
            $table->unsignedInteger('free_period_months')->default(0);
            $table->unsignedInteger('included_trade_units')->default(1);
            $table->boolean('active')->default(true);
            $table->boolean('public')->default(false);
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();
        });
        $this->createIfMissing('commercial_product_features', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained('commercial_products')->restrictOnDelete();
            $table->foreignId('feature_id')->constrained('commercial_features')->restrictOnDelete();
            $table->primary(['product_id', 'feature_id']);
        });
        $this->createIfMissing('commercial_plan_products', function (Blueprint $table) {
            $table->foreignId('plan_id')->constrained('commercial_subscription_plans')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('commercial_products')->restrictOnDelete();
            $table->primary(['plan_id', 'product_id']);
        });
        $this->createIfMissing('commercial_plan_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('commercial_subscription_plans')->restrictOnDelete();
            $table->string('phase', 20);
            $table->string('price_type', 30);
            $table->char('currency', 3);
            $table->string('billing_interval', 20);
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['plan_id', 'phase', 'price_type', 'currency', 'billing_interval', 'effective_from'], 'commercial_price_version');
        });
        $this->createIfMissing('business_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('business_id');
            $table->foreign('business_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreignId('plan_id')->constrained('commercial_subscription_plans')->restrictOnDelete();
            $table->string('product_area', 40)->default('motonos');
            $table->string('access_status', 20);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('free_until')->nullable();
            $table->unsignedBigInteger('legacy_subscription_id')->nullable()->unique();
            $table->timestamps();
            $table->index(['business_id', 'product_area', 'access_status', 'starts_at'], 'business_subscription_access');
        });

        if ($repairBusinessSubscriptions && DB::getDriverName() === 'mysql') {
            $this->repairBusinessSubscriptions();
        }
    }

    private function createIfMissing(string $name, Closure $definition): void
    {
        if (!Schema::hasTable($name)) {
            Schema::create($name, $definition);
        }
    }

    private function repairBusinessSubscriptions(): void
    {
        $table = 'business_subscriptions';
        $definition = array_values((array) DB::selectOne("SHOW CREATE TABLE `business_subscriptions`"))[1];
        $clauses = [];
        if (str_contains($definition, '`business_id` bigint unsigned')) {
            $clauses[] = 'MODIFY `business_id` INT UNSIGNED NOT NULL';
        }
        foreach (['business_id' => ['users', 'business'], 'plan_id' => ['commercial_subscription_plans', 'plan']] as $column => [$target, $suffix]) {
            $name = "{$table}_{$suffix}_id_foreign";
            if (!str_contains($definition, "CONSTRAINT `$name`")) {
                $clauses[] = "ADD CONSTRAINT `$name` FOREIGN KEY (`$column`) REFERENCES `$target` (`id`) ON DELETE RESTRICT";
            }
        }
        if (!str_contains($definition, '`business_subscriptions_legacy_subscription_id_unique`')) {
            $clauses[] = 'ADD UNIQUE `business_subscriptions_legacy_subscription_id_unique` (`legacy_subscription_id`)';
        }
        if (!str_contains($definition, '`business_subscription_access`')) {
            $clauses[] = 'ADD INDEX `business_subscription_access` (`business_id`, `product_area`, `access_status`, `starts_at`)';
        }
        if ($clauses) {
            DB::statement('ALTER TABLE `business_subscriptions` ' . implode(', ', $clauses));
        }
    }

    public function down(): void
    {
        foreach ([
            'business_subscriptions', 'commercial_plan_prices', 'commercial_plan_products',
            'commercial_product_features', 'commercial_subscription_plans', 'commercial_features',
            'commercial_products',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
