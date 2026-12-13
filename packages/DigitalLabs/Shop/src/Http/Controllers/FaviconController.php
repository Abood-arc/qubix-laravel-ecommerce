<?php

namespace DigitalLabs\Shop\Http\Controllers;

use Illuminate\Http\RedirectResponse;

/**
 * /favicon.ico, which browsers and search engines ask for on their own: the icon the admin uploaded
 * (Settings > Channels > Favicon), the same one every page links to. A temporary redirect, so a new
 * upload shows without waiting for browsers to forget the old one.
 */
class FaviconController extends Controller
{
    public function __invoke(): RedirectResponse
    {
        return redirect()->to(core()->getCurrentChannel()->favicon_url ?? qubix_asset('images/favicon.ico'));
    }
}
