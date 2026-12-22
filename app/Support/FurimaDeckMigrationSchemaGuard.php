<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class FurimaDeckMigrationSchemaGuard
{
    public static function ensureColumn(
        string $table,
        string $column,
        array $acceptedTypes,
        bool $nullable,
        Closure $definition,
        ?int $length = null,
        bool $unsigned = false,
    ): void {
        $schema = Schema::connection('furimadeck');

        if (! $schema->hasTable($table)) {
            throw new RuntimeException('Required FurimaDeck table is missing: '.$table);
        }

        if ($schema->hasColumn($table, $column)) {
            self::assertColumn($schema, $table, $column, $acceptedTypes, $nullable, $length, $unsigned);

            return;
        }

        $schema->table($table, static function (Blueprint $blueprint) use ($definition): void {
            $definition($blueprint);
        });

        self::assertColumn($schema, $table, $column, $acceptedTypes, $nullable, $length, $unsigned);
    }

    public static function assertColumn(
        Builder $schema,
        string $table,
        string $column,
        array $acceptedTypes,
        bool $nullable,
        ?int $length = null,
        bool $unsigned = false,
    ): void {
        $metadata = $schema->getColumn($table, $column);
        $typeName = strtolower((string) ($metadata['type_name'] ?? ''));
        $fullType = strtolower((string) ($metadata['type'] ?? ''));
        $acceptedTypes = array_map('strtolower', $acceptedTypes);

        $typeMatches = in_array($typeName, $acceptedTypes, true);
        if ($schema->getConnection()->getDriverName() === 'sqlite'
            && in_array('char', $acceptedTypes, true)
            && in_array($typeName, ['varchar', 'text'], true)) {
            $typeMatches = true;
        }
        if ($typeName === 'longtext'
            && in_array('json', $acceptedTypes, true)
            && self::isMariaDbJsonAlias($schema, $table, $column)) {
            $typeMatches = true;
        }
        if (! $typeMatches) {
            throw new RuntimeException('Existing FurimaDeck column has an incompatible type: '.$table.'.'.$column);
        }

        if ((bool) ($metadata['nullable'] ?? false) !== $nullable) {
            throw new RuntimeException('Existing FurimaDeck column has incompatible nullability: '.$table.'.'.$column);
        }

        if ($length !== null && preg_match('/\((\d+)\)/', $fullType, $matches) === 1 && (int) $matches[1] !== $length) {
            throw new RuntimeException('Existing FurimaDeck column has an incompatible length: '.$table.'.'.$column);
        }

        if ($length !== null && $schema->getConnection()->getDriverName() !== 'sqlite' && preg_match('/\((\d+)\)/', $fullType) !== 1 && ! in_array($typeName, ['text', 'longtext'], true)) {
            throw new RuntimeException('Existing FurimaDeck column length cannot be verified: '.$table.'.'.$column);
        }

        if ($unsigned && $schema->getConnection()->getDriverName() !== 'sqlite' && ! str_contains($fullType, 'unsigned')) {
            throw new RuntimeException('Existing FurimaDeck column is not unsigned: '.$table.'.'.$column);
        }
    }

    public static function ensureIndex(
        string $table,
        array $columns,
        string $name,
        bool $unique,
        Closure $definition,
    ): void {
        $schema = Schema::connection('furimadeck');
        $expectedColumns = array_map('strtolower', $columns);

        foreach ($schema->getIndexes($table) as $index) {
            $actualColumns = array_map('strtolower', (array) ($index['columns'] ?? []));
            if ($actualColumns === $expectedColumns) {
                if ((bool) ($index['unique'] ?? false) !== $unique) {
                    throw new RuntimeException('Existing FurimaDeck index has incompatible uniqueness: '.$table.'.'.$name);
                }

                return;
            }

            if (strtolower((string) ($index['name'] ?? '')) === strtolower($name)) {
                throw new RuntimeException('Existing FurimaDeck index name is used by a different definition: '.$table.'.'.$name);
            }
        }

        $schema->table($table, static function (Blueprint $blueprint) use ($definition): void {
            $definition($blueprint);
        });

        foreach ($schema->getIndexes($table) as $index) {
            $actualColumns = array_map('strtolower', (array) ($index['columns'] ?? []));
            if ($actualColumns === $expectedColumns && (bool) ($index['unique'] ?? false) === $unique) {
                return;
            }
        }

        throw new RuntimeException('FurimaDeck index could not be verified after creation: '.$table.'.'.$name);
    }


    private static function isMariaDbJsonAlias(Builder $schema, string $table, string $column): bool
    {
        if (! in_array($schema->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }

        $version = (string) $schema->getConnection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        if (! str_contains(strtolower($version), 'mariadb')) {
            return false;
        }

        $constraints = DB::connection('furimadeck')->select(
            <<<'SQL'
                SELECT CHECK_CLAUSE
                FROM information_schema.CHECK_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA = DATABASE()
                    AND TABLE_NAME = ?
                SQL,
            [$table],
        );
        $requiredCheck = 'json_valid('.strtolower($column).')';

        foreach ($constraints as $constraint) {
            $clause = strtolower((string) ($constraint->CHECK_CLAUSE ?? ''));
            $normalizedClause = str_replace(chr(96), '', $clause);
            $normalizedClause = str_replace(['"', ' ', "\t", "\r", "\n"], '', $normalizedClause);
            if (str_contains($normalizedClause, $requiredCheck)) {
                return true;
            }
        }

        return false;
    }
    public static function ensureForeignKey(
        string $table,
        string $column,
        string $referencedTable,
        string $onDelete,
        string $name,
        Closure $definition,
    ): void {
        $schema = Schema::connection('furimadeck');
        $expectedColumn = strtolower($column);
        $expectedTarget = strtolower($referencedTable);
        $expectedDelete = strtolower($onDelete);
        $expectedName = strtolower($name);

        foreach ($schema->getForeignKeys($table) as $foreignKey) {
            $columns = array_map('strtolower', (array) ($foreignKey['columns'] ?? []));
            $actualName = strtolower((string) ($foreignKey['name'] ?? ''));

            if ($actualName === $expectedName && $columns !== [$expectedColumn]) {
                throw new RuntimeException('Existing FurimaDeck foreign key name is used by a different definition: '.$table.'.'.$name);
            }

            if ($columns !== [$expectedColumn]) {
                continue;
            }

            $targetMatches = strtolower((string) ($foreignKey['foreign_table'] ?? '')) === $expectedTarget
                && array_map('strtolower', (array) ($foreignKey['foreign_columns'] ?? [])) === ['id'];
            $delete = strtolower((string) ($foreignKey['on_delete'] ?? ''));
            $deleteMatches = $delete === $expectedDelete
                || ($expectedDelete === 'restrict' && $delete === 'no action');

            if (! $targetMatches || ! $deleteMatches) {
                throw new RuntimeException('Existing FurimaDeck foreign key is incompatible: '.$table.'.'.$column);
            }

            return;
        }

        $schema->table($table, static function (Blueprint $blueprint) use ($definition): void {
            $definition($blueprint);
        });

        foreach ($schema->getForeignKeys($table) as $foreignKey) {
            if (array_map('strtolower', (array) ($foreignKey['columns'] ?? [])) !== [$expectedColumn]
                || strtolower((string) ($foreignKey['foreign_table'] ?? '')) !== $expectedTarget
                || array_map('strtolower', (array) ($foreignKey['foreign_columns'] ?? [])) !== ['id']) {
                continue;
            }

            $delete = strtolower((string) ($foreignKey['on_delete'] ?? ''));
            if ($delete === $expectedDelete || ($expectedDelete === 'restrict' && $delete === 'no action')) {
                return;
            }
        }

        throw new RuntimeException('FurimaDeck foreign key could not be verified after creation: '.$table.'.'.$column.' -> '.$referencedTable);
    }
}
