<?php

namespace Modules\Broadcasts\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Broadcasts\Services\Contacts;

/**
 * Отписка по ссылке из письма. Работает без входа в систему: получатель — не сотрудник.
 */
class UnsubscribeController extends Controller
{
    public function show($token)
    {
        $contact = DB::table('broadcast_contacts')->where('token', $token)->first();

        return view('broadcasts::unsubscribe', [
            'contact' => $contact,
            'done'    => $contact && $contact->email && Contacts::isOptedOut('email', $contact->email),
        ]);
    }

    /** Кнопка на странице или «отписаться в один клик» из почтовой программы (RFC 8058). */
    public function confirm(Request $request, $token)
    {
        $contact = DB::table('broadcast_contacts')->where('token', $token)->first();
        if ($contact && $contact->email) {
            Contacts::optOut('email', $contact->email);
        }

        return view('broadcasts::unsubscribe', ['contact' => $contact, 'done' => (bool) $contact]);
    }
}
