# Content API

An app reads and changes a site's content over HTTP, at addresses that start with `/api/v1/` on the site's own domain. This page gets you to a first answer and a first saved entry. The examples use a site at `http://localhost:8000` with a public model called Posts.

StarSystem's source also has a small website that reads this API, in the folder `examples/website`.

## Reading without a key

Anyone can read the published entries of a model the site has opened under Public access in the admin.

```bash
curl "http://localhost:8000/api/v1/entries/posts?limit=2&fields=title,price"
```

```json
{
    "data": [
        {
            "id": 4,
            "model": "posts",
            "published": true,
            "created_at": "2026-12-25T00:30:18Z",
            "updated_at": "2026-12-25T00:30:18Z",
            "trashed_at": null,
            "version": 1,
            "fields": { "title": "Hello", "price": 12.5 }
        },
        {
            "id": 3,
            "model": "posts",
            "published": true,
            "created_at": "2026-12-25T00:30:18Z",
            "updated_at": "2026-12-25T00:30:18Z",
            "trashed_at": null,
            "version": 1,
            "fields": { "title": "Rye bread", "price": 6 }
        }
    ],
    "next_cursor": "eyJwIjoiZGpJNmV5SnJJam9pSkdsa0lpd2laQ0k2SW1SbGMyTWlMQ0pwWkNJNk0zMCIsInEiOiIwYzYzMmM1NTU2MDFmNzhmNTQ3YzcxNjBmM2RhM2EzMiJ9"
}
```

Leave out `fields` to get every field. A draft is never listed here, and asking for one by its id gives the same 404 as an id that doesn't exist.

A picture from the media library inside a rich text value can have an address that starts with `/files/`, with no domain. Put your StarSystem site's domain in front of it.

`GET /api/v1/models` tells which models you can reach and what their fields are called, so start there on a site you don't know.

### Finding the right entries

A filter names a field, how to compare it, and a value. This finds posts of at most 10, the most expensive first.

```bash
curl -g "http://localhost:8000/api/v1/entries/posts?filter[price][lte]=10&sort=-price"
```

`-g` stops curl from reading the square brackets as a pattern of its own.

| Write                                                     | To find entries whose field                                    |
| :-------------------------------------------------------- | :------------------------------------------------------------- |
| `filter[title]=Hello`                                     | equals the value                                               |
| `filter[title][not]=Hello`                                | is filled in with anything else                                |
| `filter[price][gte]=10`                                   | is at least the value (`gt`, `lt` and `lte` work the same way) |
| `filter[title][in][]=Hello&filter[title][in][]=Sourdough` | is one of a list (`not_in` turns it around)                    |
| `filter[title][starts_with]=He`                           | begins with the text                                           |
| `filter[price][empty]=true`                               | holds nothing                                                  |

Only a field marked `filterable` in the model's description can be filtered or sorted by. The site's owner switches that on in the model builder.

### Reading on

A list holds up to `limit` entries, 25 unless you ask for another number, and never more than 100. When `next_cursor` isn't `null`, send it back as `cursor` with the same filter and sort. A page can come back with fewer entries than you asked for, so go on until `next_cursor` is `null`.

## Using a key

Create a key under API keys in the admin and send it in a header. Keep it on a server. A browser won't send it to another domain, and anyone who opens a page could read it there.

```bash
export KEY="ssk_your_key"
curl http://localhost:8000/api/v1/models/posts -H "Authorization: Bearer $KEY"
```

The answer lists under `permissions` what this key may do with the model. A key that can see all entries gets drafts too.

### Creating an entry

```bash
curl http://localhost:8000/api/v1/entries/posts \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 7d0c5b1e-first-post" \
  -d '{"fields": {"title": "Sourdough", "price": 9}}'
```

The entry comes back with its new `id`. `Idempotency-Key` is a text you make up for each new entry. If the connection breaks before the answer arrives, send the same request again. You get the first answer, and no second entry.

### Changing and publishing it

Only the fields you send change. Put the `version` you last read beside them, and the change is refused with 409 when somebody else saved the entry in the meantime.

```bash
curl -X PATCH http://localhost:8000/api/v1/entries/posts/5 \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -d '{"version": 1, "fields": {"published": true}}'
```

A key without the publish permission can write drafts. It can't tick the published box or change an entry that is already published.

### Removing it

An entry goes to the trash first, and can be deleted for good from there.

```bash
curl -X POST http://localhost:8000/api/v1/entries/posts/5/trash -H "Authorization: Bearer $KEY"
curl -X POST http://localhost:8000/api/v1/entries/posts/5/restore -H "Authorization: Bearer $KEY"
```

`DELETE /api/v1/entries/posts/5` deletes a trashed entry. Nothing brings it back.

### Uploading a file

```bash
curl http://localhost:8000/api/v1/files \
  -H "Authorization: Bearer $KEY" \
  -F "file=@oven.png" -F "folder=2026/shop" -F "alt=Bread in a stone oven"
```

Put the `id` from the answer into a file field of an entry.

### Describing a file

The alt text of a picture is what somebody who can't see it gets instead. A file without one has `"alt": null` in the list and on its own address.

```bash
curl -X PATCH http://localhost:8000/api/v1/files/0b9f6f0e-2c1d-4a55-9a41-8c5b7f0e2d11 \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -d '{"alt": "Bread in a stone oven"}'
```

The key needs "Set the alt text of files", and a refusal calls it `edit_files`. The text is at most 1,000 characters, and `null` or an empty text removes it. The new text shows at once wherever the file is used. So when a published entry holds the file, a key also needs the publish permission for each model with such an entry, and when the site's settings hold it (a logo, for example), the publish permission for any one model. Without that the change is refused with 403, and a refusal calls it `publish`. Sending the text the file already has changes nothing and is not refused. A file can't be renamed, moved or deleted here.

### A page made of blocks

A field of type `blocks` holds a list, in the order the page shows it. Each block has a `type` and the values of that type under `data`. The model's description lists the types you can add to the field on this site, and the values of each, under `settings.types`.

```bash
curl -X PATCH http://localhost:8000/api/v1/entries/pages/3 \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -d '{"fields": {"body": [
        {"type": "hero", "data": {"title": "Fresh bread daily", "button_text": "Visit us", "button_link": "/contact"}},
        {"type": "text", "data": {"body": "<p>We open at seven.</p>"}}
      ]}}'
```

Every block you read has an `id`. Sending the field replaces the whole list, so send back the blocks you want to keep, with their ids. A value left out of `data` is emptied. A block of a kind the site no longer has is read with `"data": null`. Send it back like that to keep it, since its values can't be changed. A picture that was deleted is read as null. Sending the block back keeps its place, in case the file is restored.

A block with `"hidden": true` is kept but not shown to visitors. A key that sees only what is published, and a caller without a key, don't get such a block at all, and it stays where it was when such a key sends the list back. It still counts toward the block limit. For a key that sees drafts, leaving `hidden` out keeps the block as it is, `true` hides it and `false` shows it.

## When the answer is no

Every refusal has the same four names.

```json
{
    "code": "validation_failed",
    "message": "Price must be a number.",
    "pointer": "/body/fields/price",
    "details": {
        "errors": [
            {
                "pointer": "/body/fields/price",
                "message": "Price must be a number."
            },
            { "pointer": "/body/fields/title", "message": "Title is required." }
        ]
    }
}
```

Let your code decide by `code`, which stays the same within this version. `message` is for you and its wording can change. `pointer` says which part of the request was wrong.

A caller without a key gets 120 requests a minute and a key gets 300. Above that the answer is 429, and `Retry-After` says how many seconds to wait. Whoever runs the install can change both numbers with `STARSYSTEM_API_REQUESTS_WITHOUT_KEY` and `STARSYSTEM_API_REQUESTS_WITH_KEY`.

An answer without a key may be kept for 60 seconds by a browser or a cache, so a change can take that long to show. `STARSYSTEM_API_CACHE_SECONDS` sets another time.

## Hear about changes

A website that is built ahead of time can't see that an editor corrected a price. Add the address of your build hook or automation under Connections, Webhooks, and StarSystem calls it when public content changes. The address has to be `https` on the usual port and reachable from the internet. Most build hooks, such as those of static site hosts, take the call as it is.

```json
{
    "event": "content.changed",
    "site": "https://bakery.example",
    "sent_at": "2026-12-25T10:00:00Z",
    "changes": [
        { "model": "posts", "entry": 42, "change": "updated", "public": true }
    ],
    "more": false
}
```

`change` is `created`, `updated`, `trashed`, `restored`, `public_access` or `test`, and `public` says whether anyone can read it now. `public_access` means a whole model was opened, closed or deleted, or that another checkbox publishes its entries, so `entry` is `null`. `updated` with a `null` entry means a public model was renamed, or its fields were renamed, added, removed or changed, and the call comes once that has finished, with the model's name as it is now. Renaming a file, changing its alt text, throwing it away or bringing it back shows as `updated` for each published entry that holds it. A test has `null` for the model too. One call names at most 100 changes, and `more` is `true` when there were others, in which case read your lists again. The call holds no field values, so read those from this API. Later additions only add names, which you can ignore.

Nothing is sent when a draft changes. Answer with any status from 200 to 299 within 5 seconds. A redirect counts as a failure. A failed call is tried again after 1, 5, 30, 120 and 720 minutes, and is dropped after the sixth try. What changes in the meantime joins the waiting call, which is then tried within 5 minutes and has at least three tries left. A test call that gets through sends the waiting call at once. Trying again needs the host's scheduled run, so without one a failed call waits for your next change.

### Checking that a call is genuine

Adding a webhook shows its signing secret once. Each call carries the header `X-StarSystem-Signature`, which reads `t=1798192800,v1=` followed by a code. The code is the HMAC with SHA-256 of the time, a dot and the body exactly as it arrived, with your secret as the key. Refuse a call whose code differs or whose time is more than a few minutes away, so that a copied call can't be sent again later. The header can get more parts, so read each by its name. Split it at commas, take `t`, accept the call when any `v1` matches and ignore the rest.

```php
$body = file_get_contents('php://input');
$time = '';
$codes = [];

foreach (explode(',', $_SERVER['HTTP_X_STARSYSTEM_SIGNATURE'] ?? '') as $part) {
    [$name, $value] = explode('=', $part, 2) + [1 => ''];

    if ($name === 't') {
        $time = $value;
    } elseif ($name === 'v1') {
        $codes[] = $value;
    }
}

$expected = hash_hmac('sha256', "{$time}.{$body}", $secret);
$genuine = ctype_digit($time)
    && abs(time() - (int) $time) <= 300
    && array_filter($codes, fn ($code) => hash_equals($expected, $code)) !== [];
```

```js
import { createHmac, timingSafeEqual } from 'node:crypto';

// body is the raw text of the request, before any parsing.
function genuine(body, header, secret) {
    const parts = (header ?? '').split(',').map((part) => part.split('='));
    const time = parts.find(([name]) => name === 't')?.[1] ?? '';
    if (!/^\d+$/.test(time) || Math.abs(Date.now() / 1000 - Number(time)) > 300)
        return false;
    const expected = createHmac('sha256', secret)
        .update(`${time}.${body}`)
        .digest();
    return parts.some(
        ([name, code]) =>
            name === 'v1' &&
            /^[0-9a-f]{64}$/.test(code ?? '') &&
            timingSafeEqual(expected, Buffer.from(code, 'hex')),
    );
}
```

## Show a draft on your own website

Someone who writes for your site can look at a saved draft on a website you built yourself, before publishing it. This works for the models that are open under Public access.

First write down where your website shows previews, under Connections, Preview address, such as `https://www.example.com/preview`. The form of a saved entry then has a button that opens that page with one query name added, `preview_code`. Nothing else is added, so your address may have a query of its own.

The code works once, within 2 minutes. Your website trades it for a preview token, without a key.

```bash
curl http://localhost:8000/api/v1/preview \
  -H "Content-Type: application/json" \
  -d '{"preview_code": "spc_the_code_from_the_address"}'
```

```json
{
    "data": {
        "token": "spt_the_token",
        "expires_at": "2026-12-26T10:00:00Z",
        "model": "pages",
        "id": 3
    }
}
```

Then read the entry, with the token in a header of its own.

```bash
curl http://localhost:8000/api/v1/entries/pages/3 -H "X-StarSystem-Preview: spt_the_token"
```

The entry comes back as it is saved, in the usual shape, and `published` is `false` for a draft. The token holds no values, so asking again after another save shows the new ones. Any other read with the token gives what a caller without a key gets, and a change is refused. Don't send a key with it. Both requests count toward the limit of a caller without a key.

### What your website has to do

- Trade the code on your server. Keep the token in a cookie that is `HttpOnly`, `Secure`, `SameSite=Lax` and limited to the address of that preview, then redirect to an address without the code. `Strict` would lose the cookie, because the person arrives from another website.
- Take the model and the id from the answer to the trade, never from the address.
- Read past your own cache, and send the page with `Cache-Control: private, no-store`, `X-Robots-Tag: noindex` and `Referrer-Policy: no-referrer`.
- Leave the code and the token out of your logs.

A website without a server does both requests from the browser, which a page on any domain may do. It takes the code out of the address with `history.replaceState` and keeps the token in a variable, not in the browser's storage. Loading the page again then means pressing the button again.

A preview shows what publishing would show. A linked entry that isn't published has an id and no name, and a hidden block is left out.

### When a preview ends

A token lasts 60 minutes, and `expires_at` says when that is. It ends sooner when the person who pressed the button may no longer view the entry, when the model stops being public, and when the preview address is changed or removed. Signing out doesn't end it. The answer is then 401 with `preview_ended` or `preview_invalid`, so ask the person to press the button again. An entry in the trash is 404 with `entry_not_found`.
