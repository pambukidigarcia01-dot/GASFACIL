<?php
declare(strict_types=1);

/** Províncias, municípios e comunas de Angola (assets/data/angola-locais.json). */

function angolaLocations(): array
{
    static $data = null;
    if ($data === null) {
        $raw = @file_get_contents(__DIR__ . '/../assets/data/angola-locais.json');
        $decoded = $raw ? json_decode($raw, true) : null;
        $data = is_array($decoded) && isset($decoded['provinces']) ? $decoded['provinces'] : [];
    }
    return $data;
}

/** Confirma que a comuna pertence ao município e este à província. */
function isValidAngolaLocation(string $province, string $municipality, string $commune): bool
{
    foreach (angolaLocations() as $p) {
        if ($p['name'] !== $province) {
            continue;
        }
        foreach ($p['municipalities'] as $m) {
            if ($m['name'] === $municipality) {
                return in_array($commune, $m['communes'], true);
            }
        }
    }
    return false;
}

/** Linhas organizadas do endereço de entrega: [[rótulo, valor], ...] (pedidos antigos mostram só o que existe). */
function addressRows(array $order): array
{
    $rows = [];
    $add = static function (string $label, $value) use (&$rows): void {
        $value = trim((string)($value ?? ''));
        if ($value !== '') {
            $rows[] = [$label, $value];
        }
    };
    $add('Província', $order['province'] ?? '');
    $add('Município', ($order['municipality'] ?? '') !== '' ? $order['municipality'] : ($order['city'] ?? ''));
    $add('Comuna', $order['commune'] ?? '');
    $add('Bairro', $order['neighborhood'] ?? '');
    $add('Rua', $order['street'] ?? '');
    $add('Nº da casa', $order['street_number'] ?? '');
    $add('Complemento', $order['complement'] ?? '');
    return $rows;
}

/** Contacto completo: indicativo (+244) + telefone em 9XX XXX XXX. */
function contactLabel(array $order): string
{
    $digits = preg_replace('/\D+/', '', (string)($order['phone'] ?? '')) ?: '';
    if (str_starts_with($digits, '244') && strlen($digits) > 9) {
        $digits = substr($digits, 3);
    }
    $phone = strlen($digits) === 9 ? trim(chunk_split($digits, 3, ' ')) : $digits;
    $code = trim((string)($order['postal_code'] ?? ''));
    $code = str_starts_with($code, '+') ? $code : '+244';
    return $code . ' ' . $phone;
}
