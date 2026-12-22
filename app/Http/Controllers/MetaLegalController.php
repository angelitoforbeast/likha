<?php

namespace App\Http\Controllers;

use App\Services\Meta\MetaApp;

/**
 * Spec 454 amendment 1: the public pages of the server's Meta app (privacy policy, terms, data deletion instructions),
 * adapted from the IncepxionBot app's pages. They belong to the app: a server without a Meta app (MetaApp::on) has no
 * such pages, 404. A deletion request's status page (MetaCallbackController::status) follows the same rule.
 */
class MetaLegalController extends Controller
{
    public function privacy()
    {
        return $this->page('privacy');
    }

    public function terms()
    {
        return $this->page('terms');
    }

    public function deletion()
    {
        return $this->page('deletion');
    }

    private function page(string $kind)
    {
        abort_unless(MetaApp::on(), 404);

        return view('meta.legal', ['kind' => $kind, 'code' => null, 'done' => null]);
    }
}
