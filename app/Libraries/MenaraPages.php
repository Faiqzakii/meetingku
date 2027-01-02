<?php

namespace App\Libraries;

use RuntimeException;

final class MenaraPages
{
    public const LIMIT = 500;
    private const MAX_PAGES = 100;

    public static function snapshot(callable $fetch): array
    {
        $after = '';
        $cursor = null;
        $seen = $records = [];
        do {
            self::visit($seen, $after);
            $query = ['afterId' => $after, 'limit' => self::LIMIT];
            if ($cursor !== null) {
                $query['snapshotCursor'] = $cursor;
            }
            $page = $fetch('snapshot', $query);
            self::validate($page);
            $cursor ??= self::token($page['snapshotCursor'] ?? null);
            if ($page['data'] === [] || (array_key_exists('snapshotCursor', $page) && $page['snapshotCursor'] !== $cursor)) {
                throw new RuntimeException('Snapshot kosong atau cursor berubah.');
            }
            foreach ($page['data'] as $employee) {
                $record = self::employee($employee);
                $id = $record['menara_id'];
                if (isset($records[$id])) {
                    throw new RuntimeException('ID ganda pada snapshot.');
                }
                // Deleted employees are absent from snapshots. Reappearance restores a tombstone.
                $records[$id] = $record + ['deleted' => 0];
            }
            if ($page['hasMore']) {
                $after = self::identity($page['nextAfterId'] ?? null)
                    ?? throw new RuntimeException('ID halaman Menara tidak valid.');
            }
        } while ($page['hasMore']);

        return [$cursor, $records];
    }

    public static function changes(callable $fetch, string $cursor): \Generator
    {
        $seen = [];
        do {
            self::visit($seen, $cursor);
            $page = $fetch('changes', ['since' => $cursor, 'limit' => self::LIMIT]);
            self::validate($page);
            $next = self::token($page['nextCursor'] ?? null);
            if (isset($seen[$next]) && ($next !== $cursor || $page['hasMore'] || $page['data'] !== [])) {
                throw new RuntimeException('Cursor Menara berulang.');
            }
            $records = $departures = $unitExits = [];
            foreach ($page['data'] as $change) {
                $action = $change['action'] ?? null;
                if (!in_array($action, ['CREATE', 'UPDATE', 'UPSERT', 'INSERT', 'DELETE'], true)) {
                    throw new RuntimeException('Jenis perubahan Menara tidak dikenal.');
                }
                $record = self::employee($change['pegawai'] ?? null);
                if ($action === 'DELETE') {
                    $record['deleted'] = 1;
                }
                $id = $record['menara_id'];
                if (!empty($record['deleted']) || (array_key_exists('status', $record)
                    && !in_array($record['status'], ['AKTIF', 'CUTI'], true))) {
                    $departures[$id] = true;
                }
                if (array_key_exists('unit_code', $record) && $record['unit_code'] !== AccountAccess::UNIT_CODE) {
                    $unitExits[$id] = true;
                }
                $records[$id] = $record + ($records[$id] ?? []);
            }
            yield [$next, $records, !$page['hasMore'], $departures, $unitExits];
            $cursor = $next;
        } while ($page['hasMore']);
    }

    private static function validate(mixed $page): void
    {
        if (!is_bool($page['hasMore'] ?? null) || !is_array($page['data'] ?? null)
            || !array_is_list($page['data']) || count($page['data']) > self::LIMIT) {
            throw new RuntimeException('Halaman Menara tidak valid.');
        }
    }

    private static function visit(array &$seen, string $token): void
    {
        if (count($seen) >= self::MAX_PAGES || isset($seen[$token])) {
            throw new RuntimeException('Batas halaman Menara terlampaui atau halaman berulang.');
        }
        $seen[$token] = true;
    }

    public static function identity(mixed $id): ?string
    {
        if (is_int($id) && $id > 0) {
            return (string) $id;
        }
        if (!is_string($id) || $id === '' || mb_strlen($id) > 128
            || preg_match('/\A\s|\s\z|\p{Cc}/u', $id) !== 0) {
            return null;
        }
        return $id;
    }

    public static function validCursor(mixed $value): bool
    {
        return is_string($value) && $value !== '' && trim($value) === $value
            && strlen($value) <= 4096 && preg_match('/[\x00-\x1f\x7f]/', $value) === 0;
    }

    private static function token(mixed $value): string
    {
        if (!self::validCursor($value)) {
            throw new RuntimeException('Cursor Menara tidak valid.');
        }
        return $value;
    }

    private static function employee(mixed $employee): array
    {
        $id = self::identity($employee['id'] ?? null) ?? throw new RuntimeException('ID Menara tidak valid.');
        $record = ['menara_id' => $id];
        foreach (['nip' => 18, 'namaLengkap' => 100, 'status' => 32] as $field => $length) {
            if (!array_key_exists($field, $employee)) {
                continue;
            }
            $value = $employee[$field];
            if ($value !== null && (!is_string($value) || mb_strlen($value) > $length || str_contains($value, "\0")
                || ($field === 'nip' && !preg_match('/\A[0-9]{18}\z/', $value)))) {
                throw new RuntimeException('Data pegawai Menara tidak valid.');
            }
            $record[$field === 'namaLengkap' ? 'nama' : $field] = $value;
        }
        if (array_key_exists('unitKerja', $employee)) {
            $unit = $employee['unitKerja'];
            if ($unit === null) {
                $record['unit_code'] = null;
            } elseif (!is_array($unit)) {
                throw new RuntimeException('Unit kerja Menara tidak valid.');
            } elseif (array_key_exists('code', $unit)) {
                $code = $unit['code'];
                if ($code !== null && (!is_string($code) || $code === '' || mb_strlen($code) > 64
                    || preg_match('/[\\x00-\\x1f\\x7f]/', $code))) {
                    throw new RuntimeException('Kode unit Menara tidak valid.');
                }
                $record['unit_code'] = $code;
            }
        }
        if (array_key_exists('deleted', $employee)) {
            if (!is_bool($employee['deleted'])) {
                throw new RuntimeException('Penanda penghapusan Menara tidak valid.');
            }
            $record['deleted'] = (int) $employee['deleted'];
        }
        return $record;
    }
}
