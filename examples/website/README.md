# Example website

A small website that shows the pages and news of a StarSystem site in a design of its own, through the [content API](../../docs/content-api.md). It's here so you can read the whole path once, from a list to a preview and a webhook. It isn't a starting point for a real website, a package or a framework.

## Run it

You need Node 22.9 or newer, and a StarSystem site at `http://localhost:8000` with the starter website made from its dashboard. Then, in this folder, run these.

```bash
cp .env.example .env
npm start
```

Open `http://localhost:3000`. There is nothing to install. You see the home page, and News says there is none yet. About and Contact join the menu once you publish them.

If StarSystem is somewhere else, set `STARSYSTEM_URL` in `.env` to the address that answers, without a redirect.

## What to read first

| File         | What it does                                                    |
| :----------- | :-------------------------------------------------------------- |
| `server.js`  | Maps each address to what answers it, and sets the headers.     |
| `pages.js`   | Draws the layout, a page, the news list and one news entry.     |
| `api.js`     | Asks the content API and keeps answers for a minute.            |
| `blocks.js`  | Has one function for each block type.                           |
| `html.js`    | Escapes every value and says which addresses may become links.  |
| `preview.js` | Trades a preview code and keeps the token in a cookie.          |
| `webhook.js` | Checks that a call comes from StarSystem and empties the cache. |

## See a draft

In StarSystem, under Connections, Preview address, save `http://localhost:3000/preview`. Open About, which the starter website leaves as a draft, and press "Preview on localhost:3000".

StarSystem sends your browser to `/preview` with a code that works once. The website trades it for a token, keeps the token in a cookie that only this server reads, and goes on to an address without the code. A preview shows what is saved, so save first. It ends after an hour.

## Changes at once

The webhook needs an `https` address that the internet can reach, so on your own computer a change takes up to a minute to show. Once the website is online, add `https://your-website/webhook` under Connections, Webhooks, and put the signing secret into `.env` as `WEBHOOK_SECRET`. A cache or CDN in front of StarSystem can still hold an answer for 60 seconds.

## What a real website adds

Your own fields and design come first. After that you'll likely want smaller sizes of each picture, a sitemap, redirects for addresses that changed, and a cache that several processes share.

It also needs a limit on visitors. All of them reach StarSystem from this server's one network address, and one address gets 120 requests a minute without a key. A request for an address that doesn't exist counts too.

## Tests

```bash
npm test
```

They run against a stand-in for the content API, so StarSystem doesn't have to be running.
