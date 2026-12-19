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
        if (in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)
            && DB::getDriverName() === 'mysql') {
            $connection = DB::connection();
            $connection->statement("SET SESSION sql_mode = CONCAT(@@sql_mode, ',ANSI_QUOTES')");
            $connection->setQueryGrammar(new MySqlWithSqliteSpelling($connection));

            if (RefreshDatabaseState::$migrated) {
                $connection->statement('ALTER TABLE workspaces AUTO_INCREMENT = 1');
            }
        }

        return parent::setUpTraits();
    }
}
