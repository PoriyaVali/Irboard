<?php

namespace Tests\Unit;

use App\Utils\SqlScript;
use PHPUnit\Framework\TestCase;

/**
 * v2board:install and v2board:update run database/install.sql and
 * database/update.sql through SqlScript::statements(). The installer used to
 * join all lines and split on every ";", which cut CREATE TABLE statements
 * whose column comments contain ";" and let a "--" comment hide the statement
 * after it: a fresh install silently had no v2_product, v2_user_network,
 * v2_stat_user_device or v2_mirror_export.
 */
class SqlScriptTest extends TestCase
{
    public function testSemicolonsInsideQuotesStayInTheStatement(): void
    {
        $sql = "CREATE TABLE `t` (`a` int COMMENT 'one; two', `b` int COMMENT \"x;y\");\n"
            . "INSERT INTO `t` VALUES (1, 'it''s; fine'), (2, 'back\\'slash; too');\n";

        $this->assertSame([
            "CREATE TABLE `t` (`a` int COMMENT 'one; two', `b` int COMMENT \"x;y\")",
            "INSERT INTO `t` VALUES (1, 'it''s; fine'), (2, 'back\\'slash; too')",
        ], SqlScript::statements($sql));
    }

    public function testCommentsAreDroppedAndNeverHideTheNextStatement(): void
    {
        $sql = "-- a comment; with a semicolon\n"
            . "CREATE TABLE `a` (`id` int);\n"
            . "# hash comment; too\n"
            . "/* block; comment\n spanning lines */ DROP TABLE IF EXISTS `b`;\n"
            . "--\n"
            . "CREATE TABLE `b` (`id` int) -- trailing; comment\n"
            . ";\n";

        $this->assertSame([
            'CREATE TABLE `a` (`id` int)',
            'DROP TABLE IF EXISTS `b`',
            'CREATE TABLE `b` (`id` int)',
        ], SqlScript::statements($sql));
    }

    public function testNoEmptyStatements(): void
    {
        $this->assertSame([], SqlScript::statements(''));
        $this->assertSame([], SqlScript::statements(";\n  ;\n-- only a comment\n"));
        $this->assertSame(['SET NAMES utf8mb4'], SqlScript::statements("SET NAMES utf8mb4;\n\n"));
    }

    public function testInstallSqlGivesEveryTableAsOneWholeStatement(): void
    {
        $file = file_get_contents(__DIR__ . '/../../database/install.sql');
        preg_match_all('/^CREATE TABLE `([^`]+)`/m', $file, $m);
        $tables = $m[1];
        $this->assertGreaterThanOrEqual(72, count($tables));
        $this->assertSame($tables, array_values(array_unique($tables)), 'a table is created twice');

        $creates = [];
        foreach (SqlScript::statements($file) as $statement) {
            $this->assertMatchesRegularExpression(
                '/^(SET|DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) /',
                $statement,
                'a statement starts in the middle of another one'
            );
            if (preg_match('/^CREATE TABLE `([^`]+)`/', $statement, $c)) {
                $this->assertMatchesRegularExpression('/\) ENGINE=\w+[^;]*$/', $statement, $c[1] . ' is cut short');
                $creates[] = $c[1];
            }
        }
        $this->assertSame($tables, $creates);
        // Column comments that once broke the installer reach the server whole.
        $this->assertStringContainsString("or as<number>; null when unknown'", implode("\n", SqlScript::statements($file)));
    }

    public function testUpdateSqlStatementsAllStartWithAKeyword(): void
    {
        $statements = SqlScript::statements(file_get_contents(__DIR__ . '/../../database/update.sql'));
        $this->assertNotEmpty($statements);
        foreach ($statements as $statement) {
            $this->assertMatchesRegularExpression('/^(SET|CREATE|ALTER|INSERT|UPDATE|DROP|DELETE|RENAME) /i', $statement);
        }
    }
}
