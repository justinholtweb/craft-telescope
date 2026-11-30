<?php

declare(strict_types=1);

namespace justinholtweb\telescope\reports;

/**
 * A titled table a host site adds to a comparison report — "stale listings",
 * "products with no traffic" — through `Reports::EVENT_DEFINE_SECTIONS`.
 *
 * Telescope knows nothing about the host's content, so a table is just
 * columns and rows of display values. A row may carry a `url` key, which the
 * templates use to link the row's first cell; it is never shown as a column.
 */
final class ReportTable
{
    /**
     * @param array<string, string> $columns row key => column heading, in display order
     * @param list<array<string, scalar|null>> $rows
     */
    public function __construct(
        public readonly string $handle,
        public readonly string $title,
        public readonly array $columns,
        public readonly array $rows = [],
        public readonly string $intro = '',
        public readonly string $emptyMessage = 'Nothing to report.',
        /** Rows shown in the summary email; the PDF and CP show them all. */
        public readonly int $emailLimit = 5,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'handle' => $this->handle,
            'title' => $this->title,
            'intro' => $this->intro,
            // A list of pairs, not a map: MySQL's JSON type re-sorts object
            // keys, which would scramble the column order in the archive.
            'columns' => array_map(
                static fn(string $key, string $label): array => [$key, $label],
                array_keys($this->columns),
                array_values($this->columns),
            ),
            'rows' => $this->rows,
            'emptyMessage' => $this->emptyMessage,
            'emailLimit' => $this->emailLimit,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $columns = [];
        foreach (is_array($data['columns'] ?? null) ? $data['columns'] : [] as $key => $column) {
            if (is_array($column) && count($column) === 2) {
                [$key, $column] = array_values($column);
            }

            if (is_scalar($column)) {
                $columns[(string)$key] = (string)$column;
            }
        }

        $rows = [];
        foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $row) {
            if (is_array($row)) {
                $rows[] = array_map(static fn($value) => is_scalar($value) || $value === null ? $value : null, $row);
            }
        }

        return new self(
            handle: (string)($data['handle'] ?? ''),
            title: (string)($data['title'] ?? ''),
            columns: $columns,
            rows: $rows,
            intro: (string)($data['intro'] ?? ''),
            emptyMessage: (string)($data['emptyMessage'] ?? 'Nothing to report.'),
            emailLimit: max(0, (int)($data['emailLimit'] ?? 5)),
        );
    }
}
