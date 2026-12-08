<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaskCommentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'body' => $this->body,
            'author_name' => $this->author?->profile?->full_name ?: $this->author?->name,
            'author_avatar_url' => $this->author?->profile?->avatar,
            'created_at' => $this->created_at->toISOString(),
        ];
    }
}
