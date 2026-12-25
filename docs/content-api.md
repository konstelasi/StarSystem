# Content API

An app reads and changes a site's content over HTTP, at addresses that start with `/api/v1/` on the site's own domain. This page gets you to a first answer and a first saved entry. The examples use a site at `http://localhost:8000` with a public model called Posts.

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

`GET /api/v1/models` tells which models you can reach and what their fields are called, so start there on a site you don't know.

### Finding the right entries

A filter names a field, how to compare it, and a value. This finds posts of at most 10, the most expensive first.

```bash
curl -g "http://localhost:8000/api/v1/entries/posts?filter[price][lte]=10&sort=-price"
```

`-g` stops curl from reading the square brackets as a pattern of its own.

| Write | To find entries whose field |
| :-- | :-- |
| `filter[title]=Hello` | equals the value |
| `filter[title][not]=Hello` | is filled in with anything else |
| `filter[price][gte]=10` | is at least the value (`gt`, `lt` and `lte` work the same way) |
| `filter[title][in][]=Hello&filter[title][in][]=Sourdough` | is one of a list (`not_in` turns it around) |
| `filter[title][starts_with]=He` | begins with the text |
| `filter[price][empty]=true` | holds nothing |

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

## When the answer is no

Every refusal has the same four names.

```json
{
  "code": "validation_failed",
  "message": "Price must be a number.",
  "pointer": "/body/fields/price",
  "details": {
    "errors": [
      { "pointer": "/body/fields/price", "message": "Price must be a number." },
      { "pointer": "/body/fields/title", "message": "Title is required." }
    ]
  }
}
```

Let your code decide by `code`, which stays the same within this version. `message` is for you and its wording can change. `pointer` says which part of the request was wrong.

A caller without a key gets 120 requests a minute and a key gets 300. Above that the answer is 429, and `Retry-After` says how many seconds to wait. Whoever runs the install can change both numbers with `STARSYSTEM_API_REQUESTS_WITHOUT_KEY` and `STARSYSTEM_API_REQUESTS_WITH_KEY`.

An answer without a key may be kept for 60 seconds by a browser or a cache, so a change can take that long to show. `STARSYSTEM_API_CACHE_SECONDS` sets another time.
