<?php

namespace Metalinked\McpUndo;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Metalinked\McpUndo\Models\Change;

/**
 * One row of a logged change, and the row it is about as it is now.
 */
final class Entry
{
    public readonly Table $table;

    public readonly ?Model $model;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(public readonly array $data)
    {
        $this->model = isset($data['model']) ? Snapshot::newModel($data['model']) : null;
        $this->table = $this->model
            ? Table::of($this->model->getConnection(), $this->model->getTable())
            : Table::of(DB::connection($data['connection']), $data['table']);
    }

    public function isCreation(): bool
    {
        return $this->data['before'] === null;
    }

    public function isRemoval(): bool
    {
        return $this->data['after'] === null;
    }

    // Nothing identifies the row but its values
    public function isKeyless(): bool
    {
        return ! $this->model && $this->data['key'] === null;
    }

    // Its user can read it or delete it, and that is not work to keep
    public function isNotification(): bool
    {
        return $this->isCreation() && $this->table->baseName() === 'notifications';
    }

    /**
     * Columns whose later changes do not count.
     *
     * @return list<string>
     */
    public function ignored(): array
    {
        return [...Snapshot::ignored($this->model), ...($this->isNotification() ? ['read_at'] : [])];
    }

    /**
     * The value that tells the row apart for a model whose key has this name.
     */
    public function keyFor(string $name): mixed
    {
        return $this->data['id'] ?? $this->data['key'][$name] ?? $this->data['before'][$name] ?? $this->data['after'][$name] ?? null;
    }

    public function current(): ?array
    {
        return $this->table->find($this->model ? [$this->model->getKeyName() => $this->data['id']] : $this->data['key']);
    }

    /**
     * The model as it is now, or as it was if it is gone.
     */
    public function currentModel(): Model
    {
        // Locked, because without it MySQL answers with the row as it was when the transaction began
        return $this->model->newQueryWithoutScopes()->useWritePdo()->lockForUpdate()->find($this->data['id'])
            ?? Snapshot::newModel($this->data['model'])->setRawAttributes($this->data['before'] ?? [], true);
    }

    public function label(): string
    {
        return self::describe($this->data);
    }

    /**
     * Add to the entries of a change what was written after it, so that each row is there
     * once, with how it ended up.
     *
     * @param  list<array<string, mixed>>  $entries
     * @param  list<array<string, mixed>>  $later
     * @return list<array<string, mixed>>
     */
    public static function merge(array $entries, array $later): array
    {
        $merged = [];

        foreach ([...$entries, ...$later] as $data) {
            $entry = new self($data);
            $row = $entry->isKeyless() ? count($merged) : $entry->table->id().'|'.implode("\0", $entry->model ? [$data['id']] : $data['key']);

            if (! $first = $merged[$row] ?? null) {
                $merged[$row] = $data;

                continue;
            }

            $before = $first['before'] === null ? null : $first['before'] + ($data['before'] ?? []);
            $after = $data['after'] === null ? null : [...$first['after'] ?? [], ...$data['after']];

            $merged[$row] = [...$first, 'before' => $before, 'after' => $after, 'op' => match (true) {
                $before === null => Change::CREATE,
                $after === null => Change::DELETE,
                default => Change::UPDATE,
            }];
        }

        return array_values(array_filter($merged, fn (array $data) => $data['before'] !== null || $data['after'] !== null));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function describe(array $data): string
    {
        if (isset($data['model'])) {
            return class_basename($data['model']).' #'.self::readable($data['id']);
        }

        if (isset($data['relation'])) {
            return class_basename($data['relation']['model']).' #'.self::readable($data['relation']['id']).': '.$data['relation']['name'];
        }

        $key = $data['key'] ?? null;

        return $data['table'].match (true) {
            ! $key => '',
            count($key) === 1 => ' #'.self::readable(reset($key)),
            default => ' ('.implode(', ', array_map(fn (string $column, mixed $value) => $column.' '.self::readable($value), array_keys($key), $key)).')',
        };
    }

    // Keys can be bytes, such as UUIDs in a binary column
    public static function readable(mixed $value): mixed
    {
        return is_string($value) && ! mb_check_encoding($value, 'UTF-8') ? '0x'.bin2hex($value) : $value;
    }

    /**
     * What kind of change it is for the record it belongs to.
     *
     * @param  array<string, mixed>  $data
     * @return array{action: string, type: ?string, id: mixed}
     */
    public static function subject(array $data): array
    {
        return match (true) {
            isset($data['model']) => ['action' => $data['op'], 'type' => $data['model'], 'id' => $data['id']],
            isset($data['relation']) => ['action' => Change::UPDATE, 'type' => $data['relation']['model'], 'id' => $data['relation']['id']],
            default => ['action' => $data['op'], 'type' => null, 'id' => null],
        };
    }
}
