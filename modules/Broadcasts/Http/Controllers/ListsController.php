<?php

namespace Modules\Broadcasts\Http\Controllers;

use App\Mailbox;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Broadcasts\Services\Contacts;
use Modules\Channels\Services\ChannelRegistry;

/** Списки получателей: вставить, загрузить файлом, взять из переписки. */
class ListsController extends Controller
{
    public function index()
    {
        $this->guard();
        $lists = DB::table('broadcast_lists as l')
            ->leftJoin('broadcast_contacts as c', 'c.list_id', '=', 'l.id')
            ->groupBy('l.id', 'l.name', 'l.created_at', 'l.updated_at', 'l.created_by')
            ->select('l.*', DB::raw('COUNT(c.id) as total'), DB::raw('COUNT(c.email) as with_email'),
                DB::raw('COUNT(c.customer_id) as with_telegram'))
            ->orderBy('l.name')->get();

        return view('broadcasts::lists.index', ['lists' => $lists]);
    }

    public function store(Request $request)
    {
        $this->guard();
        $request->validate(['name' => 'required|string|max:191']);
        $id = DB::table('broadcast_lists')->insertGetId([
            'name'       => trim((string) $request->input('name')),
            'created_by' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect()->route('broadcasts.lists.show', ['id' => $id]);
    }

    public function show($id)
    {
        $list = $this->findOrFail((int) $id);
        $contacts = DB::table('broadcast_contacts as c')
            ->leftJoin('customers as cu', 'cu.id', '=', 'c.customer_id')
            ->where('c.list_id', $list->id)
            ->select('c.*')
            ->orderBy('c.id')->get();
        $accounts = ChannelRegistry::accounts();
        // У кого какие боты: человек может писать одному боту и не писать другому.
        $bots = DB::table('channel_contacts')
            ->whereIn('customer_id', $contacts->pluck('customer_id')->filter()->all() ?: [0])
            ->get()->groupBy('customer_id');
        $optEmail = DB::table('broadcast_optouts')->where('kind', 'email')->pluck('value')->flip()->all();
        $optTg = DB::table('broadcast_optouts')->where('kind', 'telegram')->pluck('value')->flip()->all();
        $inviteAccount = null;
        foreach ($accounts as $a) {
            // Приглашение «Запустить» бывает только у бота.
            if ($a->active && $a->driver === 'telegram' && $a->setting('username')) {
                $inviteAccount = $a;
                break;
            }
        }

        return view('broadcasts::lists.show', [
            'list'          => $list,
            'contacts'      => $contacts,
            'bots'          => $bots,
            'accounts'      => collect($accounts)->keyBy('id'),
            'optEmail'      => $optEmail,
            'optTg'         => $optTg,
            'inviteAccount' => $inviteAccount,
            'mailboxes'     => Mailbox::whereNotIn('id', ChannelRegistry::channelMailboxIds() ?: [0])->orderBy('name')->get(),
        ]);
    }

    public function rename(Request $request, $id)
    {
        $list = $this->findOrFail((int) $id);
        $request->validate(['name' => 'required|string|max:191']);
        DB::table('broadcast_lists')->where('id', $list->id)->update(['name' => trim((string) $request->input('name')), 'updated_at' => now()]);

        return redirect()->route('broadcasts.lists.show', ['id' => $list->id]);
    }

    /** Вставленный текст или файл CSV / TXT. */
    public function add(Request $request, $id)
    {
        $list = $this->findOrFail((int) $id);
        $request->validate(['text' => 'nullable|string|max:500000', 'file' => 'nullable|file|max:5120']);
        $text = (string) $request->input('text', '');
        if ($request->hasFile('file')) {
            $raw = (string) file_get_contents($request->file('file')->getRealPath());
            // Excel сохраняет CSV в Windows-1251 — переводим, иначе имена превратятся в «кракозябры».
            if (!mb_check_encoding($raw, 'UTF-8')) {
                $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1251');
            }
            $text .= "\n".preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        }
        [$rows, $bad] = Contacts::parse($text);
        $added = Contacts::add($list->id, $rows);
        $msg = 'Добавлено: '.$added.'.';
        if (count($rows) > $added) {
            $msg .= ' Уже были в списке: '.(count($rows) - $added).'.';
        }
        if ($bad) {
            $msg .= ' Пропущено строк без почты и Telegram: '.$bad.'.';
        }
        \Session::flash($added ? 'flash_success_floating' : 'flash_error_floating', $msg);

        return redirect()->route('broadcasts.lists.show', ['id' => $list->id]);
    }

    /** Из переписки: все, кто писал боту, или все, кто писал в почтовый ящик. */
    public function import(Request $request, $id)
    {
        $list = $this->findOrFail((int) $id);
        $source = (string) $request->input('source');
        $rows = [];
        if (preg_match('/^account:(\d+)$/', $source, $m) && ChannelRegistry::account((int) $m[1])) {
            $rows = Contacts::fromAccount((int) $m[1]);
        } elseif (preg_match('/^mailbox:(\d+)$/', $source, $m) && Mailbox::find((int) $m[1])) {
            $rows = Contacts::fromMailbox((int) $m[1]);
        } else {
            abort(422);
        }
        $added = Contacts::add($list->id, $rows);
        \Session::flash('flash_success_floating', 'Найдено в переписке: '.count($rows).', добавлено новых: '.$added.'.');

        return redirect()->route('broadcasts.lists.show', ['id' => $list->id]);
    }

    public function removeContact($id, $contact)
    {
        $list = $this->findOrFail((int) $id);
        DB::table('broadcast_contacts')->where('list_id', $list->id)->where('id', (int) $contact)->delete();

        return redirect()->route('broadcasts.lists.show', ['id' => $list->id]);
    }

    public function destroy($id)
    {
        $list = $this->findOrFail((int) $id);
        if (DB::table('broadcasts')->where('list_id', $list->id)->whereIn('status', ['running', 'paused'])->exists()) {
            \Session::flash('flash_error_floating', 'По этому списку идёт рассылка — сначала её завершите или удалите.');

            return redirect()->route('broadcasts.lists.show', ['id' => $list->id]);
        }
        DB::table('broadcast_contacts')->where('list_id', $list->id)->delete();
        DB::table('broadcast_lists')->where('id', $list->id)->delete();
        \Session::flash('flash_success_floating', 'Список удалён. Отписки сохранены — они общие для всех списков.');

        return redirect()->route('broadcasts.lists');
    }

    private function findOrFail(int $id)
    {
        $this->guard();
        $list = DB::table('broadcast_lists')->where('id', $id)->first();
        if (!$list) {
            abort(404);
        }

        return $list;
    }

    private function guard(): void
    {
        if (!auth()->user() || !auth()->user()->isAdmin()) {
            abort(403);
        }
    }
}
