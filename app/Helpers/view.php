<?php
declare(strict_types=1);

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function report_reference(array $report): string
{
    return $report['reference_number'] ?? ('DTR-LEGACY-' . $report['id']);
}

function recorded_work_duration(int $minutes): string
{
    return sprintf('%d h %02d min', intdiv($minutes, 60), $minutes % 60);
}

function report_timing_label(array $fields): ?string
{
    return match ($fields['submission_timing'] ?? null) {
        'early' => 'Submitted early',
        'backdated' => 'Backdated report',
        'normal', 'authorized_future' => null,
        default => !empty($fields['entry_opened_at']) && !empty($fields['report_date'])
            && $fields['report_date'] < report_local_date($fields['entry_opened_at']) ? 'Backdated report' : null,
    };
}

function report_clock(?string $time): string
{
    return $time === null ? '' : substr($time, 0, 5);
}

function report_timestamp(?string $utc): string
{
    if ($utc === null) {
        return '—';
    }
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone(date_default_timezone_get()))
        ->format('d M Y, H:i');
}

function report_local_date(string $utc): string
{
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone(date_default_timezone_get()))
        ->format('Y-m-d');
}

function ngn_amount(?string $decimal): string
{
    if ($decimal === null) {
        return 'Unavailable';
    }
    [$whole, $fraction] = explode('.', $decimal, 2) + [1 => ''];
    return '₦' . preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/', ',', $whole) . '.' . str_pad($fraction, 2, '0');
}
