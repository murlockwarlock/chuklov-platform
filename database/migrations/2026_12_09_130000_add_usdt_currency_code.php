<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $columns = [
            'bookings' => ['payment_requirement_currency'],
            'clients' => ['preferred_currency'],
            'commerce_purchase_items' => ['currency'],
            'commerce_purchases' => ['currency'],
            'finance_accounts' => ['currency'],
            'financial_obligations' => ['currency', 'base_currency', 'display_currency', 'payment_currency', 'settlement_currency'],
            'financial_ledger_entries' => ['currency', 'payment_currency', 'base_currency', 'display_currency', 'settlement_currency'],
            'gift_certificates' => ['currency'],
            'gift_certificate_redemptions' => ['currency'],
            'gift_certificate_movements' => ['currency'],
            'organization_currency_configurations' => ['base_currency', 'display_currency'],
            'organization_allowed_currencies' => ['currency'],
            'organization_exchange_rates' => ['source_currency', 'target_currency'],
            'payment_gateway_transactions' => ['currency', 'settlement_currency'],
            'payment_gateway_events' => ['currency'],
            'payment_provider_offer_mappings' => ['currency'],
            'referral_payout_requests' => ['currency'],
            'referral_reward_conversion_snapshots' => ['source_currency', 'target_currency'],
            'referral_reward_ledger_entries' => ['currency'],
            'referral_reward_program_versions' => ['fixed_currency'],
            'services' => ['price_currency'],
            'tracker_entitlements' => ['applied_currency'],
            'tracker_plan_versions' => ['currency'],
        ];
        foreach ($columns as $table => $fields) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($fields as $field) {
                if (Schema::hasColumn($table, $field)) {
                    DB::statement('ALTER TABLE "'.$table.'" ALTER COLUMN "'.$field.'" TYPE varchar(4) USING btrim("'.$field.'"::text)');
                }
            }
        }

        $checks = DB::select(<<<'SQL'
            SELECT n.nspname AS schema_name,
                   c.relname AS table_name,
                   con.conname AS constraint_name,
                   pg_get_constraintdef(con.oid) AS definition
            FROM pg_constraint con
            JOIN pg_class c ON c.oid = con.conrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE con.contype = 'c'
              AND pg_get_constraintdef(con.oid) LIKE '%^[A-Z]{3}$%'
        SQL);

        foreach ($checks as $check) {
            $definition = str_replace('^[A-Z]{3}$', '^[A-Z]{3,4}$', (string) $check->definition);
            $table = '"'.str_replace('"', '""', (string) $check->schema_name).'"."'.str_replace('"', '""', (string) $check->table_name).'"';
            $constraint = '"'.str_replace('"', '""', (string) $check->constraint_name).'"';
            DB::statement('ALTER TABLE '.$table.' DROP CONSTRAINT '.$constraint);
            DB::statement('ALTER TABLE '.$table.' ADD CONSTRAINT '.$constraint.' '.$definition);
        }

        if (Schema::hasTable('gift_certificate_movements') && Schema::hasTable('gift_certificates')) {
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION validate_gift_certificate_movement() RETURNS trigger AS $$
                DECLARE
                    certificate_currency varchar(4);
                    certificate_amount bigint;
                BEGIN
                    SELECT currency, original_amount_minor
                    INTO certificate_currency, certificate_amount
                    FROM gift_certificates
                    WHERE organization_id = NEW.organization_id AND id = NEW.certificate_id;

                    IF certificate_currency IS NULL OR NEW.currency IS DISTINCT FROM certificate_currency THEN
                        RAISE EXCEPTION 'gift certificate movement currency is invalid';
                    END IF;

                    IF NEW.movement_type = 'issued' AND NEW.amount_minor IS DISTINCT FROM certificate_amount THEN
                        RAISE EXCEPTION 'gift certificate issued amount is invalid';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
            SQL);
        }
    }

    public function down(): void
    {
        throw new LogicException('USDT is a supported currency and is preserved by a forward-only migration.');
    }
};
