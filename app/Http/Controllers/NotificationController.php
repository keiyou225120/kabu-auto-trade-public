<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** お知らせ（docs/06 §7）。アプリの中だけに出す */
class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        return view('trading.notifications', [
            // 本番と確かめ用のお知らせは混ぜて出す（本格的に運用を始めるときに確かめ用のデータを消す。2026-11-13 利用者の依頼）
            'notifications' => Notification::with('portfolio')->orderByDesc('id')->paginate(50)->withQueryString(),
        ]);
    }

    public function read(Notification $notification): RedirectResponse
    {
        $notification->forceFill(['read_at' => now()])->save();

        return back();
    }

    public function readAll(Request $request): RedirectResponse
    {
        Notification::unread()->update(['read_at' => now()]);

        return back()->with('success', 'お知らせをすべて読んだことにしました。');
    }
}
