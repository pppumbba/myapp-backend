<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\CustomerInvite;
use App\Models\CustomerUser;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Customers a person is in, and what happens when one is made, joined or left. */
class Customers
{
    /**
     * The person's customers as the app lists them; is_admin is looked up in each one's schema.
     *
     * @return list<array{id: int, code: string, name: string, is_admin: bool}>
     */
    /** Whether this is the single edition (customers.single, APP_SINGLE): one customer, no signing up. */
    public static function single(): bool
    {
        return (bool) config('customers.single');
    }

    /** The single edition's customer: the first one (customers.first_code), else the oldest. */
    public static function only(): ?Customer
    {
        return Customer::where('code', config('customers.first_code'))->first() ?? Customer::orderBy('id')->first();
    }

    public static function listFor(User $user): array
    {
        return $user->customers()->get()->map(fn (Customer $customer) => [
            'id' => $customer->id,
            'code' => $customer->code,
            'name' => $customer->name,
            'is_admin' => CustomerSchema::run($customer, fn () => $user->isAdmin()),
        ])->all();
    }

    /**
     * A new customer with its own schema, built from the core structure (no metas, no data), and
     * $owner as its admin. Anything that fails takes the schema and the rows with it.
     */
    public static function create(User $owner, string $name): Customer
    {
        $real = self::realSchemas();
        $customer = null;
        $sql = '';
        $schema = config('customers.schema_prefix').Str::lower(Str::random(10));
        try {
            if ($real) {
                $sql = (string) file_get_contents(CoreStructure::coreFile());
                // A database of its own on MySQL, a schema in the one database on PostgreSQL.
                DB::connection('main')->statement((DbDialect::isPostgres() ? 'CREATE SCHEMA ' : 'CREATE DATABASE ').DbDialect::quote($schema, 'main'));
            }
            $customer = Customer::create(['code' => Customer::makeCode($name), 'name' => $name, 'schema_name' => $schema, 'created_by' => $owner->id]);
            CustomerUser::create(['customer_id' => $customer->id, 'user_id' => $owner->id, 'joined_at' => now()]);

            CustomerSchema::run($customer, function () use ($real, $sql, $customer, $owner) {
                if ($real) {
                    CoreStructure::load($sql);
                    self::createUsersView($customer);
                }
                $admin = Role::firstOrCreate(['code' => Role::ADMIN], ['name' => 'Administrator']);
                $owner->roles()->syncWithoutDetaching([$admin->id]);
                $owner->forgetRoles();
                // A schema of its own starts with the default apps (SQLite tests share one database: none).
                if ($real) {
                    DefaultMetas::install($owner);
                }
            });

            return $customer;
        } catch (Throwable $e) {
            if ($customer) {
                CustomerUser::where('customer_id', $customer->id)->delete();
                $customer->delete();
            }
            if ($real) {
                DB::connection('main')->statement(DbDialect::isPostgres()
                    ? 'DROP SCHEMA IF EXISTS '.DbDialect::quote($schema, 'main').' CASCADE'
                    : 'DROP DATABASE IF EXISTS '.DbDialect::quote($schema, 'main'));
            }
            throw $e;
        }
    }

    /** A new login token for $user that works in $customer. */
    public static function bindToken(User $user, Customer $customer): string
    {
        $token = $user->createToken('api');
        $token->accessToken->forceFill(['customer_id' => $customer->id])->save();

        return $token->plainTextToken;
    }

    /**
     * users inside a customer's schema: a view of the main users who are in that customer, without
     * passwords or tokens, so the customer's SQL can keep joining users.
     */
    public static function createUsersView(Customer $customer): void
    {
        // Quoted for the driver: `main`.`users` on MySQL, "main"."users" on PostgreSQL.
        $q = fn (string $name) => DbDialect::quote($name);
        $main = DbDialect::schemaOf('main');
        $columns = implode(', ', array_map(fn (string $c) => 'u.'.$q($c), ['id', 'name', 'email', 'avatar', 'theme_mode', 'ui_size', 'locale', 'created_at', 'updated_at']));
        DB::connection('customer')->statement('CREATE OR REPLACE VIEW '.$q('users')." AS
            SELECT {$columns}
            FROM ".$q($main).'.'.$q('users').' u
            JOIN '.$q($main).'.'.$q('customer_users').' cu ON cu.'.$q('user_id').' = u.'.$q('id').' AND cu.'.$q('customer_id').' = '.(int) $customer->id);
    }

    /** Separate schemas exist on MySQL and MariaDB (databases) and PostgreSQL (schemas); SQLite (tests) keeps one database. */
    private static function realSchemas(): bool
    {
        return DbDialect::hasSchemas();
    }

    /** Letters and digits of invite codes: none that look alike (0/O, 1/I/L). */
    public const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** How a typed code is looked up: upper case, without spaces or dashes. */
    public static function normalizeCode(string $typed): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', $typed));
    }

    public static function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (CustomerInvite::where('code', $code)->exists());

        return $code;
    }

    /**
     * $user joins the customer of the invite $typed, with the invite's roles (those that still
     * exist). Already in it: nothing changes and no use is counted.
     */
    public static function join(User $user, string $typed): Customer
    {
        return DB::connection('main')->transaction(function () use ($user, $typed) {
            $invite = CustomerInvite::where('code', self::normalizeCode($typed))->lockForUpdate()->first();
            if (! $invite || ! $invite->isUsable()) {
                throw ValidationException::withMessages(['code' => __('This code is not valid.')])->status(422);
            }
            $customer = Customer::findOrFail($invite->customer_id);
            if ($user->isIn($customer)) {
                return $customer;
            }

            CustomerUser::create(['customer_id' => $customer->id, 'user_id' => $user->id, 'invite_id' => $invite->id, 'joined_at' => now()]);
            CustomerSchema::run($customer, function () use ($user, $invite) {
                $roleIds = Role::whereIn('id', $invite->role_ids ?? [])->pluck('id')->all();
                $user->roles()->syncWithoutDetaching($roleIds);
                $user->forgetRoles();
            });
            $invite->increment('uses');

            return $customer;
        });
    }

    /**
     * The answer to signing in or up: the person, a token and their customers. With exactly one
     * customer the token already works in it (and session values are worked out there).
     *
     * @return array{user: User, token: string, customers: list<array<string, mixed>>}
     */
    public static function signedIn(User $user): array
    {
        // The single edition has no customers to pick or make: someone not in it may not sign in.
        if (self::single()) {
            $only = self::only();
            abort_unless($only && $user->isIn($only), 403, __('Your account has no access here. Ask your administrator.'));
        }
        $customers = self::listFor($user);
        if (count($customers) === 1) {
            $customer = Customer::find($customers[0]['id']);
            CustomerSchema::run($customer, fn () => SessionValues::refresh($user));

            return ['user' => $user, 'token' => self::bindToken($user, $customer), 'customers' => $customers];
        }

        return ['user' => $user, 'token' => $user->createToken('api')->plainTextToken, 'customers' => $customers];
    }

    /** Whether $user is the only admin $customer has left. */
    public static function isLastAdmin(Customer $customer, User $user): bool
    {
        $members = CustomerUser::where('customer_id', $customer->id)->pluck('user_id')->all();

        return CustomerSchema::run($customer, function () use ($members, $user) {
            $admins = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('roles.code', Role::ADMIN)->whereIn('user_roles.user_id', $members)
                ->distinct()->pluck('user_roles.user_id')->map(fn ($id) => (int) $id)->all();

            return $admins === [$user->id];
        });
    }

    /** $user is no longer in $customer: their place, their roles there and their tokens for it go. */
    public static function remove(Customer $customer, User $user): void
    {
        if (self::isLastAdmin($customer, $user)) {
            throw ValidationException::withMessages(['customer' => __('You are the last admin of this customer.')])->status(422);
        }
        CustomerSchema::run($customer, function () use ($user) {
            $user->roles()->detach();
            $user->forgetRoles();
        });
        CustomerUser::where('customer_id', $customer->id)->where('user_id', $user->id)->delete();
        $user->tokens()->where('customer_id', $customer->id)->delete();
    }
}
