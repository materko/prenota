<?php
/**
 * Vytvorí core/tests/fixtures/text.json: výstupy funkcií WordPressu pre test jadra Prenota\Core\Text.
 * Spustenie: docker compose run --rm cli wp eval-file /dev-scripts/tests/gen-text-fixtures.php > core/tests/fixtures/text.json
 */
$inputs = [
    '', 'Ján Novák', '  viac   medzier  ', "riadok 1\nriadok 2\r\n\tTab", '<b>tučné</b> text', 'a < b a c > d',
    '<script>alert(1)</script>ok', 'x <a href="#">odkaz</a> y', "nový<\nriadok", '100%20 zľava %41', '50 % zľava',
    'Žltý kôň ÚPÄL ďábelské ódy', "\xC3\x28 neplatné", '&amp; &nbsp; & "úvodzovky" \'apostrof\'', 'čas 10:00–12:00 €',
    '<p>odsek</p><style>p{}</style>', 'tag <neuzavretý', '  ', 'emoji 🎉 test', "a\x00b",
];
$emails = [
    'jana@example.com', 'Jana.Novak+tag@example.co.uk', 'a@b.c', 'ab@c', 'bez-zavinaca.sk', '@example.com',
    'jana@@example.com', 'jana@example..com', 'jana@.example.com', 'jana@example.com.', 'j ana@example.com',
    'jana@exa mple.com', 'jana@-example.com', 'jana@example-.com', 'jána@example.com', 'jana@exámple.com',
    'jana@localhost', 'x@y.zz', "jana@example.com\n", 'JANA@EXAMPLE.COM', 'jana<script>@example.com',
];
$colors = ['', '#fff', '#FFFFFF', '#abcd', 'fff', '#ggg', 'red', '#12345', '#123456'];
$keys   = ['Rzv_Key-1', 'á b c', 'UPPER', 'a.b/c', '  x  '];
$urls   = [
    ['https://web.example/', ['rzv_rate' => 'abc123']],
    ['https://web.example/rezervacia/?page_id=5', ['rzv_manage' => 'Tok3n']],
    ['https://web.example/x?a=1#kotva', ['b' => '2']],
    ['https://web.example/x?a=1&b=2', ['a' => '9']],
];
$urlEsc = [
    '', 'https://web.example/x?a=1&b=2', 'http://web.example/a&b', 'web.example/a?b=1&c=2',
    '/rezervacia/?a=1&b=2', '#kotva&x', '?a=1&b=2', "mailto:jana@example.com?subject=Ahoj a vitaj & dakujem",
    'tel:+421900123456', 'javascript:alert(1)', 'data:text/html,<script>alert(1)</script>',
    'http://web.example/<script>\'xss\'</script>', 'http://web.example/path with spaces',
    "http://web.example/\r\nInjected: header", 'http://web.example/caf%C3%A9', 'https://web.example/café',
    'ftp://web.example/f.txt', '  https://web.example/trim  ', 'http://web.example:8080/x?a=1',
];
$out = ['text' => [], 'textarea' => [], 'strip' => [], 'esc' => [], 'is_email' => [], 'email' => [], 'color' => [], 'key' => [], 'url' => [], 'url_esc' => []];
foreach ($inputs as $s) {
    $out['text'][]     = [$s, sanitize_text_field($s)];
    $out['textarea'][] = [$s, sanitize_textarea_field($s)];
    $out['strip'][]    = [$s, wp_strip_all_tags($s), wp_strip_all_tags($s, true)];
    $out['esc'][]      = [$s, esc_html($s), esc_attr($s)];
}
foreach ($emails as $e) {
    $out['is_email'][] = [$e, is_email($e)];
    $out['email'][]    = [$e, sanitize_email($e)];
}
foreach ($colors as $c) {
    $out['color'][] = [$c, sanitize_hex_color($c)];
}
foreach ($keys as $k) {
    $out['key'][] = [$k, sanitize_key($k)];
}
foreach ($urls as [$u, $args]) {
    $out['url'][] = [$u, $args, add_query_arg($args, $u)];
}
foreach ($urlEsc as $u) {
    $out['url_esc'][] = [$u, esc_url($u)];
}
// Neplatné UTF-8 sa do JSON nedá zapísať, preto vstupy idú v base64.
array_walk_recursive($out, function (&$v) {
    if (is_string($v) && ! mb_check_encoding($v, 'UTF-8')) {
        $v = 'b64:' . base64_encode($v);
    }
});
echo wp_json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
