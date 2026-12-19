<?php

namespace Tests;

use Database\Seeders\TestCatalogueSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlWithSqliteSpelling;

abstract class TestCase extends BaseTestCase
{
    /**
     * الفهارسُ المرجعيّةُ تُبذَرُ مرّةً لكلِّ عمليّةٍ لا مرّةً لكلِّ اختبار.
     *
     * ⚠️ `RefreshDatabase` يقرأُ هذه الخاصّيّةَ في `migrateFreshUsing()` ويُمرِّرُها
     * إلى `migrate:fresh --seeder=…` داخلَ `migrateDatabases()` — أي **قبلَ**
     * `beginDatabaseTransaction()` وقبلَ لقطةِ الـPDO في الذاكرة. فالبذرُ يقعُ
     * مرّةً واحدةً وتبقى صفوفُه أساساً تُلغى فوقَه معاملةُ كلِّ اختبار.
     *
     * انظرْ `TestCatalogueSeeder` لِما تحملُه وسببِ أمانِ النقل.
     */
    protected $seeder = TestCatalogueSeeder::class;

    /**
     * The nightly MySQL run (`nightly.yml`); on SQLite this does nothing.
     *
     * ⚠️ A rolled-back insert gives its id back on SQLite and not on InnoDB, so
     * «the first workspace is 1» — which 31 factories write — held on one engine
     * only. The reset must run BEFORE the test's transaction opens: ALTER TABLE
     * commits whatever is open. That is why it sits here and not in a hook.
     */
    protected function setUpTraits()
    {
        if (DB::getDriverName() !== 'mysql'
            || ! in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)) {
            return parent::setUpTraits();
        }

        // In the config, not `SET SESSION`: `migrate:fresh` reconnects half-way.
        // The list is Laravel's own strict one plus ANSI_QUOTES.
        config(['database.connections.mysql.modes' => [
            'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'NO_ZERO_IN_DATE', 'NO_ZERO_DATE',
            'ERROR_FOR_DIVISION_BY_ZERO', 'NO_ENGINE_SUBSTITUTION', 'ANSI_QUOTES',
        ]]);
        DB::purge();

        if (RefreshDatabaseState::$migrated) {
            DB::statement('ALTER TABLE workspaces AUTO_INCREMENT = 1');
        }

        $uses = parent::setUpTraits();

        DB::connection()->setQueryGrammar(new MySqlWithSqliteSpelling(DB::connection()));

        return $uses;
    }
}
