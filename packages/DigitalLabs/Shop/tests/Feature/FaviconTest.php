<?php

use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;

/**
 * Browsers and search engines also ask for /favicon.ico on their own. It answers with the icon the
 * admin uploaded (Settings > Channels > Favicon), the same one every page links to.
 */
it('sends /favicon.ico to the channel favicon', function () {
    core()->getCurrentChannel()->forceFill(['favicon' => 'channel/1/jj-mark.png'])->save();

    get('/favicon.ico')->assertRedirect(Storage::url('channel/1/jj-mark.png'));
});

it('sends /favicon.ico to the default icon when the channel has none', function () {
    core()->getCurrentChannel()->forceFill(['favicon' => null])->save();

    get('/favicon.ico')->assertRedirect(qubix_asset('images/favicon.ico'));
});

it('links the favicon without claiming a size it may not have', function () {
    // The page itself, not a copy cached before this change.
    config(['responsecache.enabled' => false]);

    core()->getCurrentChannel()->forceFill(['favicon' => 'channel/1/jj-mark.png'])->save();

    $html = get('/')->assertOk()->getContent();

    preg_match('/<link\s[^>]*rel="icon"[^>]*>/s', $html, $link);

    expect($link[0] ?? '')->toContain('href="'.Storage::url('channel/1/jj-mark.png').'"')
        ->not->toContain('sizes=');
});
