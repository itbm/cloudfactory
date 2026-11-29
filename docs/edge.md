# Edge settings and pages of the brand

This document describes the settings of a website in the edge proxy that are not its
protection, and the pages that the visitors see in place of a website. For the edge proxy and
the protection of a website, refer to
[architecture.md](architecture.md#the-edge-proxy).

## The pages

The panel makes four pages. Each page is a full HTML page with no script, no image and no
external file.

| Page | When the visitors see it |
| --- | --- |
| `maintenance` | The website is in maintenance mode. |
| `suspended` | The customer of the website is suspended. |
| `stopped` | The owner of the website stopped it. |
| `newWebsite` | The PHP website is new, and the owner did not upload files. |

Each page has the brand of the customer of the website: the name and the colour of the brand,
a link to the panel and the support email. The `suspended` and `stopped` pages have a link to
sign in to the panel. The `newWebsite` page says who hosts the website. The pages have no logo,
because a logo can be 256 KB and the agent keeps each page in its state.

The page has the header `Cache-Control: no-store` and the tag `<meta name="robots"
content="noindex">`.

The edge proxy also has a built-in page for a website with a bandwidth block, with the status
503. The panel does not make this page, and the page has no brand. Refer to
[plans.md](plans.md#bandwidth-block).

### Texts of the pages

Each page has a title and a message. The panel has a built-in text for each one.

- An administrator changes the texts of the default brand. Go to **Settings** > **Brand** >
  **Website pages**.
- A reseller changes the texts of its own brand. Go to **Brand** > **Website pages**.
- The API is `/v1/edge-pages`. A website owner cannot change the texts.

A reseller that changed no text gets the built-in texts, never the texts of the default brand.
Thus a customer of a reseller never sees the hosting company.

The texts are plain text. The panel escapes each character, so a text cannot add HTML or a
script to the domain of a customer. An empty line in a message starts a new paragraph. A title
is one line of 120 characters or less. A message is 1000 characters or less.

When a brand changes its texts, its name, its colour, its support email or its panel domain,
the panel sends the new pages to each website of the brand that shows a page now: each stopped
website and each website in maintenance mode. The limit is 500 websites for each change. The
other websites get the new pages with their next job.

## Maintenance mode

In maintenance mode, the edge proxy gives the maintenance page with the status 503 and the
header `Retry-After: 600` to each visitor. Search engines keep the pages of the website when
they get the status 503. The container of the website continues to run.

The allowed addresses see the website. The edge proxy compares the address that connects to
it. The protection of the website (the IP address rules, the sign-in limit, the protected
paths and the firewall) applies to the allowed addresses.

To turn on maintenance mode:

1. Open the website.
2. Open the **Settings** tab. The **WordPress** tab also has the card.
3. In **Allowed addresses**, add the addresses that must see the website. Click **Allow my
   address** to add the address of your computer.
4. Optional: in **Message**, write a message for the visitors. An empty message uses the
   message of the brand.
5. Click **Turn on maintenance mode**.

To see the page before you turn it on, click **Preview the page**.

With the command line tool:

```sh
cf maintenance on shop.example.com --allow-me --message "The shop opens again at 14:00."
cf maintenance show shop.example.com
cf maintenance off shop.example.com
```

A change keeps the parts that it does not have. When you turn off maintenance mode, the
allowed addresses and the message stay for the next time.

Only a website with domains has a maintenance mode. A private website and a worker get no
requests from the internet. You cannot change the maintenance mode of a suspended customer.

## How the panel sends the pages

The panel keeps the maintenance mode in the column `edge` of the website, and the texts of a
reseller in the column `edge_pages` of the customer. The texts of the default brand are in the
setting `edge_pages`.

The jobs do not have the pages. The panel makes the pages each time that it sends a job, as
for the protection. Thus a job that waited in the queue does not undo a later change.

- `SetWebsiteEdge` has the value `edge`: the maintenance mode with its page and allowed
  addresses, and the page of a stopped website. The agent changes only the route of the website.
- `SetWebsitePower` has the value `edge`, so that a stop for a suspension gets the `suspended`
  page and a stop by the owner gets the `stopped` page.
- Each job with the website (for example `SetRuntime` and `Deploy`) has the value in
  `website.edge`.
- `CreateWebsite` has the value `defaultPage`: the `newWebsite` page.

When a suspension starts or ends, a website that its owner stopped before gets a
`SetWebsiteEdge` job with the new page.

## How the agent applies the settings

The agent checks the value before it changes the route:

- Each allowed address is an IPv4 or IPv6 address or a range, with no zone. The edge proxy gets
  the masked range, for example `203.0.113.0/24` for `203.0.113.7/24`.
- The list has 200 addresses or less.
- Each page is valid UTF-8 and 32 KB or less.

The route of a website has these handlers, in this order:

1. `log_append`, for the access log.
2. A stopped website: the stopped page with the status 503. The route has no other handler.
3. A website with a bandwidth block: the bandwidth page with the status 503. The route has no
   other handler.
4. The maintenance mode: a request from an allowed address goes to the next handler. Each other
   request gets the maintenance page with the status 503.
5. The protection of the website.
6. The website.

The agent keeps the value and the bandwidth block with the website in its state file. A start
of the agent makes the routes again with them.

The agent writes the `newWebsite` page to `public/index.php` of a new PHP website, when the
document root is `public` and the directory is empty. The file starts with a PHP comment that
has the text "Cloudfactory made this page", so that the WordPress install replaces the file. The agent refuses a page that has `<?`: the
texts of a brand are not code.
