<?php

namespace Neo4j\Neo4jLaravel\Console;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Neo4j\Neo4jLaravel\Schema\Neo4jSchemaBuilder;

/**
 * Show Neo4j labels, relationship types, constraints, and optional label detail.
 *
 * Graph counterpart to inspecting a relational schema: use it interactively, or
 * with `--json` as a schema dump for tooling and CI.
 */
final class ShowNeo4jSchemaCommand extends Command
{
    protected $signature = 'neo4j:schema
                            {label? : Optional node label to detail (columns + indexes)}
                            {--database=neo4j : Neo4j connection name}
                            {--json : Output the schema snapshot as JSON}';

    protected $description = 'Show Neo4j schema (labels, relationship types, constraints, indexes)';

    public function handle(DatabaseManager $db): int
    {
        $connection = (string) $this->option('database');

        try {
            $builder = $db->connection($connection)->getSchemaBuilder();
        } catch (\Throwable $e) {
            $this->components->error("Could not open connection [{$connection}]: {$e->getMessage()}");

            return self::FAILURE;
        }

        if (! $builder instanceof Neo4jSchemaBuilder) {
            $this->components->error(
                "Connection [{$connection}] is not a Neo4j connection. Pass --database=<neo4j connection name>."
            );

            return self::FAILURE;
        }

        $label = $this->argument('label');

        try {
            $status = $builder->getSchemaStatus(is_string($label) && $label !== '' ? $label : null);
        } catch (\Throwable $e) {
            $this->components->error("Could not read Neo4j schema: {$e->getMessage()}");

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->renderStatus($status);

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function renderStatus(array $status): void
    {
        $this->info('Labels');
        $this->line($status['labels'] === [] ? '  (none)' : '  '.implode(', ', $status['labels']));

        $this->newLine();
        $this->info('Relationship types');
        $this->line(
            $status['relationship_types'] === []
                ? '  (none)'
                : '  '.implode(', ', $status['relationship_types'])
        );

        $this->newLine();
        $this->info('Constraints'.($status['label'] ? " ({$status['label']})" : ''));
        if ($status['constraints'] === []) {
            $this->line('  (none)');
        } else {
            $this->table(
                ['name', 'type', 'entity', 'columns', 'owners'],
                array_map(static fn (array $row): array => [
                    $row['name'] ?? '',
                    $row['type'] ?? '',
                    $row['entity_type'] ?? '',
                    implode(', ', $row['columns'] ?? []),
                    implode(', ', $row['labels_or_types'] ?? []),
                ], $status['constraints'])
            );
        }

        if ($status['label'] === null) {
            return;
        }

        $this->newLine();
        $this->info("Columns observed on :{$status['label']} (empty until nodes exist)");
        if ($status['columns'] === []) {
            $this->line('  (none)');
        } else {
            $this->table(
                ['name', 'type'],
                array_map(static fn (array $row): array => [$row['name'] ?? '', $row['type'] ?? ''], $status['columns'])
            );
        }

        $this->newLine();
        $this->info("Indexes for :{$status['label']}");
        if ($status['indexes'] === []) {
            $this->line('  (none)');
        } else {
            $this->table(
                ['name', 'type', 'unique', 'primary', 'columns'],
                array_map(static fn (array $row): array => [
                    $row['name'] ?? '',
                    $row['type'] ?? '',
                    ! empty($row['unique']) ? 'yes' : 'no',
                    ! empty($row['primary']) ? 'yes' : 'no',
                    implode(', ', $row['columns'] ?? []),
                ], $status['indexes'])
            );
        }
    }
}
