<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user   = $request->user();
        $unread = (int) $request->boolean('unread_only');

        $query = $user->notifications();
        if ($unread) $query->whereNull('read_at');

        $items = $query->orderByDesc('created_at')->limit(100)->get()->map(fn($n) => [
            'id'         => $n->id,
            'type'       => $n->type,
            'data'       => $n->data,
            'read_at'    => $n->read_at?->toISOString(),
            'created_at' => $n->created_at?->toISOString(),
        ]);

        return $this->success([
            'items'        => $items,
            'unread_count' => $user->unreadNotifications()->count(),
        ]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $n = $request->user()->notifications()->where('id', $id)->first();
        if (!$n) return $this->notFound();
        $n->markAsRead();
        return $this->success(null, 'Прочитано');
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications->markAsRead();
        return $this->success(null, 'Всі прочитані');
    }
}
