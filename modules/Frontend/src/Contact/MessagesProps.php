<?php

namespace Modules\Frontend\Contact;

use App\Modules\ModulePageProps;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * What the Messages page lists: what visitors sent to this site, newest first.
 */
final class MessagesProps implements ModulePageProps
{
    private const PER_PAGE = 50;

    public function __construct(private readonly ContactForm $form) {}

    public function props(Request $request): array
    {
        $before = $request->query('before');
        $before = is_string($before) && ctype_digit($before) ? (int) $before : null;

        // Asked before the list, so it is never newer than what the list can show.
        $newest = VisitorMessage::query()->max('id');

        $rows = VisitorMessage::query()
            ->when($before !== null, fn ($query) => $query->where('id', '<', $before))
            ->orderByDesc('id')
            // One more than is shown, to know whether there are older ones.
            ->limit(self::PER_PAGE + 1)
            ->get();
        $shown = $rows->take(self::PER_PAGE);

        return [
            'messages' => $shown->map(fn (VisitorMessage $row) => [
                'id' => $row->id,
                'name' => $row->name,
                'email' => $row->email,
                // Encoded, since a valid address can hold "?" and "&", which a
                // mail program would read as a blind copy or a text of its own.
                'mailto' => 'mailto:'.str_replace('%40', '@', rawurlencode($row->email)),
                'phone' => $row->phone,
                'message' => $row->message,
                'at' => $row->created_at->toIso8601String(),
                'unread' => $row->read_at === null,
                'suspicious' => $row->suspicious,
                'mail_failed' => $row->mail_failed,
                'read_url' => route('frontend.messages.read', $row->id, false),
                'delete_url' => route('frontend.messages.destroy', $row->id, false),
            ])->values()->all(),
            'unread' => VisitorMessage::query()->whereNull('read_at')->count(),
            // When the form last turned people away for having taken all it takes in a day.
            'full_at' => Cache::get($this->form->fullKey()),
            // What "Mark all as read" reaches up to, whatever page is shown.
            'newest_id' => $newest === null ? null : (int) $newest,
            'read_all_url' => route('frontend.messages.read-all', absolute: false),
            'older_url' => $rows->count() > self::PER_PAGE ? $this->url(['before' => $shown->last()?->id]) : null,
            'newest_url' => $before === null ? null : $this->url(),
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function url(array $query = []): string
    {
        return route('admin.module-pages.show', ['module' => 'frontend', 'page' => 'messages', ...$query], false);
    }
}
