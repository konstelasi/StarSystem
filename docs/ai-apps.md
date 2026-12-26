# Connect an AI app

You can work on your site from an AI app such as Claude or ChatGPT. You write "add a post about Friday's sourdough", and the app creates the post on your site as a draft. You check it in the admin and publish it.

The site needs `https`, and it has to be open to the internet, because the app's maker connects to it from outside. A site on your own computer only works with an app that runs on that computer.

## Turn it on

Open **AI apps** in the admin and turn on "Let AI apps connect". The page then shows an address such as `https://bakery.example/api/mcp` and tries it from your browser. If your web host blocks something, the page says what to ask the host for.

You need a role that may create API keys, because connecting an app makes one.

## Add it in Claude

1. Open [Connectors](https://claude.ai/customize/connectors), then choose **Add** and **Add custom connector**.
2. Paste the address and keep the sign-in settings Claude finds by itself.
3. Choose **Connect**. Your browser comes back to your site.

With a Team or Enterprise plan, an owner of the organization adds the address first.

In Claude Code, run this and then sign in with `/mcp`.

```bash
claude mcp add --transport http my-site https://bakery.example/api/mcp
```

## Add it in ChatGPT

1. In ChatGPT on the web, open [Plugins](https://chatgpt.com/plugins), then choose the plus button and **Add custom MCP server**.
2. Give it a name, paste the address as the **Server URL** and choose **OAuth**.
3. Create the plugin and install it. Your browser comes back to your site.
4. In a chat, type `@` and pick it by its name.

Both makers move their menus now and then, so a button can have another name by the time you read this.

## Decide what it may do

Your site asks before it lets the app in. The page names the address the app comes from in large letters, such as `claude.ai`. Only go on if you started this yourself a moment ago.

"Write drafts" is chosen at first. The app then sees every entry of the models you tick, drafts included, and writes new ones, and you decide what goes online. Tick only the models it needs. The connection ends after 90 days unless you pick another time, and the app then asks you to sign in again.

StarSystem's own tools never delete anything for good or empty the trash, and they can't change people, roles, models or settings.

## Change something that is already online

An app that may edit but not publish can't change a published entry, because visitors would see the change at once. It suggests the change instead. Ask it to "correct our closing time wherever it says 9", and it hands in one suggestion for each page that is wrong.

The dashboard lists them under "Waiting for you". On the entry you see the difference and the app's reason, and you choose **Accept and save** or **Dismiss**. Accepting is your own save, so it passes the same checks as typing the change yourself. A suggestion can't be accepted once somebody has changed one of its fields. One that nobody decides on is deleted after 90 days, and one app can have 50 waiting.

Read the difference before you accept it. A sentence hidden in a page could steer what an app suggests, and accepting puts it online under your name.

## Change one text on a long page

A page made of blocks doesn't have to be sent back whole. Ask the app to "correct the opening hours on the home page". It reads the page, finds the passage and sends only that. A text inside a block is named by the field, the block's id and the value in the block, so the name stays right after somebody has moved the block.

```json
{
    "model": "pages",
    "id": 3,
    "version": 7,
    "replace": [
        {
            "field": "content.k3f9a2c1.body",
            "find": "until 9",
            "with": "until 8"
        }
    ]
}
```

A very long text in a block reaches the app in parts, as a long text in a field does. The site refuses a list of blocks that would cut such a text short.

A block can be hidden for now, on the entry's page or by asking the app to hide it, and shown again later. Visitors don't see it. An app whose key sees drafts reads it, marked as hidden. One whose key sees only what is published doesn't get it at all, and a change it saves leaves the block in place.

## Describe the pictures that have no description

The alt text of a picture is what somebody who can't see it gets instead. An app can add it to files that are already on the site, so you can ask it to "describe the pictures that have no alt text". It finds them in the list of files and saves one text at a time.

Tick "See files" and "Set the alt text of files" when you connect it. Neither is ticked at first. A new text shows at once on every page that uses the file, with no draft and no suggestion in between. So when a published entry holds the file, the app also needs the permission to publish for each model with such an entry, and when the site's settings hold it (a logo, for example), for any one model. Without that you change the text in the admin yourself. An app can only know what a picture shows if it can look at it, so read what it wrote.

## Find what a visitor would trip over

Ask the app to "check our pages for dead links and leftover text, and suggest corrections". It gets the same sentences the form of an entry shows, such as a link that leads to no page or "[Your phone number]" that nobody replaced. The check follows up to 20 different links on a page, for up to half a second, and says so when that wasn't all of them. The check changes nothing. A correction is saved or suggested the way any other change is, so what the app may do decides which.

An app is offered this only while the Website module is on, since that is what draws the pages. It checks only entries it may read, and it goes through a long list in several calls.

## Tools from modules

A module can offer tools of its own, such as one that says how much of a product is left. No app gets one by itself. Tick it on the page that connects the app, under "Change single permissions", or later on the app's key under **API keys**. You need the module's permission that the tool asks for, and a tool that changes what visitors see also needs the app to be allowed to publish.

A tick holds for the tool as it read that day. When an update of the module changes its wording or what it takes, the tool stops until somebody ticks it again, and the key's page says so.

Who wrote the module decides what its tools really do. StarSystem checks what an app sends and what comes back, and it can't check what happens in between. A tool that changes something does so without a person looking first, so tick only tools of a module you trust.

The key's page and the AI apps page list the tools an app has. Edit the key and remove the tick to stop one.

## Good to know

What the app reads goes to the company that runs it. If a model holds things such as customers' addresses, leave it unticked.

A text on your site can contain a sentence meant to mislead an AI, for example in an imported page. The site marks its texts as material and not as your words, which helps and is no guarantee. Drafts and few permissions are what protects you, so think twice before you let an app publish.

"Upload files" also lets the app copy a file from a web address. A misled app could put something private into such an address, so leave it closed unless you need it.

## See what it did, or stop it

The AI apps page lists each connected app with the day it was last used. Open one to see the last 50 things it saved. Every entry also shows the app as its author, and its History brings back an earlier version.

**Disconnect** stops one app from its next request on. The switch at the top stops all of them, and turning it on again brings them back.

## Apps that can't sign in

Any app that speaks the Model Context Protocol can use the address. If it can't sign in, make a key under **API keys** and have the app send it in this header.

```text
Authorization: Bearer ssk_...
```

An app may save 30 times in a minute and 500 times in 24 hours. Set `STARSYSTEM_AI_APPS_SAVES_PER_MINUTE` and `STARSYSTEM_AI_APPS_SAVES_PER_DAY` in `.env` to change that.
