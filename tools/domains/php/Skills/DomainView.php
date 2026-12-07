<?php

namespace Kodmob\Domains\Skills;

use Kodmob\Domains\DomainsModule;

/** Domain becerilerinin sohbetteki görünümü (Jarvis PresentsResult): sayılar, iş kartı, domain satırları. */
final class DomainView
{
    public static function number(int|float $n, int $decimals = 0): string
    {
        return number_format((float) $n, $decimals, ',', '.');
    }

    /** Taramanın kartı: durum rozeti, başlık, sonuçlara bağlantı. */
    public static function job(array $job): array
    {
        return [
            'badge' => DomainsModule::badge('job', (string) ($job['status'] ?? '')),
            'title' => (string) ($job['title'] ?? ''),
            'link' => ['route' => 'domains', 'params' => ['job' => (int) ($job['id'] ?? 0)], 'label' => 'Sonuçlar'],
        ];
    }

    /** @return list<array{text:string,meta?:string,badge:array{label:string,tone:string}}> */
    public static function rows(array $items): array
    {
        return array_map(static fn (array $row) => array_filter([
            'text' => (string) ($row['domain'] ?? ''),
            'meta' => ! empty($row['expires_at']) ? 'bitiş '.$row['expires_at'] : null,
            'badge' => DomainsModule::badge('domain', (string) ($row['status'] ?? '')),
        ], static fn ($v) => $v !== null), array_values(array_filter($items, 'is_array')));
    }
}
