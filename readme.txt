=== ArtistLab Event Tickets & Check-in ===
Contributors: artistlabplugins
Tags: events, tickets, event tickets, check-in, stripe
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.27.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell tickets from your own WordPress site: event pages, Stripe checkout, QR tickets by email and a check-in scanner. No fee per ticket.

== Description ==

ArtistLab Event Tickets turns your WordPress site into a box office. Create an event, add ticket types, and sell: buyers pay with Stripe, every guest gets their own QR ticket by email, and your team scans them at the door with any phone.

What makes it different from other event plugins:

* **No fee per ticket, no shop plugin needed.** ArtistLab Event Tickets sells on its own (no WooCommerce) and the money goes straight from your own Stripe account to your bank.
* **The door is built in.** A check-in scanner that runs in the phone's browser: green, amber or red with a sound, several doors at once, a ticket gets in only once, and a "Door staff" role that sees nothing else.
* **Every guest gets their own ticket.** Names per ticket, a ticket page that works offline once opened, and a waiting list that reserves freed places for the next in line.
* **Made for Europe.** Prices with VAT, legal texts and privacy handled with care (export and erase guest data, nothing sent to us), English and German included.

Made by Artist Lab (BreakFree Kultural Events, Berlin), who run events themselves.

= Events =

* A one-screen editor with live preview: title, poster, date and time in any time zone, venue or online, programme, photos and video, terms.
* Repeating events: every day, every week on chosen days, every month (the 14th or the second Friday), every 2 weeks and so on, until a date, for a number of dates or open-ended. Each date has its own tickets, stock, guest list and check-in; edit the series once and every coming date follows; leave single dates out.
* Each event gets a page with the details, the programme, speakers, the venue and a floating "Get tickets" button showing the lowest and highest price.
* The tickets get their own page (/event/name/tickets/), or sit next to the details if you prefer.
* A calendar view of your events (`[bfes_calendar]`, block and Elementor widget): a month grid with arrows, a list on phones.
* An FAQ per event (age limit, dress code, parking …), folded on the event page and as structured data.
* Event lists, ticket boxes and "Get tickets" buttons anywhere: blocks for the block editor, Elementor widgets, or shortcodes (`[bfes_events]`, `[bfes_tickets]`, `[bfes_button]`). Past events stay readable.
* "Add to calendar" (Google Calendar, Apple Calendar, Outlook) on the event page, after booking and in the ticket email, which carries the calendar file.
* Link previews with picture, date and place when an event is shared on WhatsApp, Facebook or LinkedIn, and event data for Google's search results.
* Four page designs (Studio, Ticket, Minimal and Night). They adapt to your theme and work with classic and block themes.

= Tickets that never oversell =

* Ticket types with stock, sale start and end, and minimum and maximum per order.
* Tickets are held for the buyer during checkout, so two people never get the last one.
* Free and paid tickets. Paid tickets use Stripe: cards, Apple Pay, Google Pay and Klarna, straight into your own Stripe account.
* Checkout questions per event: short or long answers, one or several options, or a tick box ("I am over 18"); required or optional; asked once per order or for every ticket. Answers show on the order, the attendee list, the CSV (a column per question) and the new-order email.
* Guest list and RSVP: free tickets can need your approval (people request, you approve or decline); put names on the guest list yourself with +1s, lists ("DJ Rahul", "Press") and notes; door staff find people by name in the scanner; guests with free tickets can give their place back.
* A waiting list for sold-out tickets: when places free up, the first in line gets them reserved for a few hours and an email to book.
* Refunds in one click from the order screen: the whole order, single tickets or an amount.
* A VAT line on orders and emails (for example "includes 19 % VAT").

= Tickets, emails and My tickets =

* Every guest gets their own ticket with a QR code: by email, and on a ticket page that also works offline once opened.
* Buyers find all their tickets on "My tickets" with an email login link, with no password. Continue with Google is optional.
* Admins get an email for each new order.

= Check-in at the door =

* Scan tickets with the browser of any phone: green, amber or red, with sound. No app needed.
* Several doors at once; a ticket only gets in once.
* "Door staff" logins see the scanner and nothing else.

= Attendees, speakers and organisers =

* Attendee lists per event, with search, check-in status and CSV export.
* Speaker and organiser profiles with photo, bio and links, shown on the event page and on their own page. Import them from a spreadsheet.
* Moving from Eventin? Import events, ticket types, buyers and check-ins in one go; old event addresses forward to the new pages.
* Photos are made smaller on upload (WebP where possible). Videos are used as uploaded; for long videos, add a YouTube or Vimeo link.

= Privacy =

* Data stays on your site.
* WordPress's personal data export and erase tools include orders and tickets.
* Guests' names and emails on tickets bought by others are included too.

= Languages =

All texts can be translated (translate.wordpress.org, Loco Translate or a .po file).

= ArtistLab Event Tickets Pro =

[ArtistLab Event Tickets Pro](https://artist-lab.com/event-tickets/) is a separate plugin that adds to ArtistLab Event Tickets. Everything above stays free.

Pro adds:

* Reserved seating: a hall builder, seat plans and a 3D view for buyers, moving guests to other seats.
* The Artist Lab Check-in app for iPhone and Android, which keeps scanning without internet.
* Ticket designs and PDF tickets in the ticket email.
* PDF invoices with VAT and credit notes, coupons, and PayPal.
* Automations by email and WhatsApp, such as reminders and "event moved".
* The page design editor and three more designs.
* Smaller videos (re-encoded on the server with ffmpeg), a video bubble and a contact card.
* Meta Pixel and Google tag, a cookie banner for the whole site, and an AI writer for event texts.

== Installation ==

1. Plugins → Add New → search for "ArtistLab Event Tickets & Check-in" → Install → Activate. The plugin makes a Checkout page and a My tickets page.
2. Event Tickets → Settings → Payments: paste your Stripe keys (test keys first) and add the webhook shown there in your Stripe dashboard. Free tickets work without Stripe.
3. Event Tickets → Add event: fill in the event, add ticket types, publish.
4. At the door: Event Tickets → Check-in on a phone. For helpers, create users with the "Door staff" role.

== Frequently Asked Questions ==

= Do you take a fee per ticket? =

No. Only Stripe's own card fees apply, and the money goes from Stripe straight to your bank account.

= Does it work with my theme? =

Yes. Event pages, checkout and tickets follow your theme's width and fonts, with classic and block themes. Colours can be changed with a few CSS variables.

= Where is the data stored? =

In your WordPress database. Orders, guests and tickets are not sent to us.

= Can I sell without Stripe? =

Free tickets (registrations) work without any payment provider. For paid tickets you need a Stripe account.

= How do I put tickets in my own page layout? =

Use the shortcode `[bfes_tickets]` in the event text (for that event) or `[bfes_tickets id="123"]` anywhere.

= What does Pro add? =

See "ArtistLab Event Tickets Pro" above. Pro is a separate plugin; ArtistLab Event Tickets must stay installed.

== External services ==

ArtistLab Event Tickets connects to these services only when you use the feature:

* **Stripe** (payments), when you enter Stripe keys. Checkout loads Stripe.js from js.stripe.com. The site calls api.stripe.com to create, confirm and refund payments; for this it sends the amount, the currency, the order number and the buyer's email. Stripe sends payment events to your site's webhook address. [Terms](https://stripe.com/legal/ssa), [Privacy policy](https://stripe.com/privacy).
* **Google sign-in** (optional "Continue with Google" on My tickets), only when you add a Google client ID and secret. The buyer is sent to accounts.google.com to sign in; the site then asks oauth2.googleapis.com for the buyer's verified email address. [Terms](https://policies.google.com/terms), [Privacy policy](https://policies.google.com/privacy).
* **Google Maps**, for events with a venue. The event page shows a map only after the visitor clicks "Show map": then the map is loaded from google.com with the venue name and address. "Directions" links (event page, ticket, ticket email) open Google Maps when clicked. Both can be switched off in Settings → Event page. [Terms](https://policies.google.com/terms), [Google Maps terms](https://maps.google.com/help/terms_maps/), [Privacy policy](https://policies.google.com/privacy).
* **Google Calendar**, only when a visitor clicks "Add to calendar" → Google Calendar: calendar.google.com opens with the event's title, date, time, place and page address filled in. The calendar file for Apple Calendar and Outlook is made on your own site. [Terms](https://policies.google.com/terms), [Privacy policy](https://policies.google.com/privacy).
* **YouTube and Vimeo**, only when you add a video link to an event or a profile. The player is loaded from youtube-nocookie.com or player.vimeo.com, and only when the visitor clicks play. [YouTube terms](https://www.youtube.com/t/terms), [Google privacy policy](https://policies.google.com/privacy), [Vimeo terms](https://vimeo.com/terms), [Vimeo privacy policy](https://vimeo.com/privacy).

ArtistLab Event Tickets sends nothing to Artist Lab.

== Included libraries ==

ArtistLab Event Tickets is GPLv2 or later. It bundles two libraries under GPL-compatible licences, unchanged:

* **FPDF 1.9** by Olivier Plathey (assets/vendor/fpdf), for the PDF tickets: permissive licence (see assets/vendor/fpdf/license.txt), compatible with the GPL. Source: [fpdf.org](http://www.fpdf.org/).
* **jsQR 1.4.0** by Cosmo Wolfe (assets/vendor/jsqr), reads QR codes in the check-in scanner when the browser has no QR reader of its own: Apache License 2.0 (see assets/vendor/jsqr/LICENSE), compatible with GPLv3, so with "GPLv2 or later". Source: [github.com/cozmo/jsQR](https://github.com/cozmo/jsQR). The file is the library's own unminified build.

== Screenshots ==

1. An event page with the floating "Get tickets" button.
2. The tickets page.
3. The event editor with live preview.
4. Check-in on a phone.
5. Orders and attendees.

== Changelog ==

= 0.27.0 =
* My tickets no longer makes WordPress accounts or logs anyone in to WordPress. After the emailed login link (or Continue with Google) the browser gets a cookie that only opens the list of tickets for that email, for 14 days or until "Log out". The "Log in" button from the email only works in the browser that showed it, and every form on the page has a nonce.
* The Event Tickets menu (dashboard, events, speakers and organisers) is for Editors and Administrators, as Orders already was: it shows sales, buyers and everyone's events.
* Event descriptions are always cleaned like post content, also for administrators.
* Leaving a waiting list from the email link takes a click on "Leave the waiting list", so email scanners that open links can't take anyone off the list. The ticket page's "I can't come" form has a nonce.
* The calendar file (.ics) is not given out for password-protected events.
* Support access no longer acts as a WordPress user: what it makes is credited to the person who created the key.
* Fix: with a block theme on WordPress 6.0 to 6.3, link previews and the search description showed the text of the whole event page instead of the event's description.

= 0.26.0 =
* New name: ArtistLab Event Tickets & Check-in. Data, settings, shortcodes and blocks stay the same.
* New: Help at the bottom of the Dashboard: three "Start here" guides and guides by topic, linking to the documentation.
* New: a map of the venue on the event page (loads from Google Maps only after a click) and "Directions" links on the event page, the ticket and the ticket email.
* Check-in on phones: the result (Let in, Already used …) now sits right under the camera, so door staff see it without scrolling.
* Security: stricter checks of form input, of password-protected events on the waiting list, and of who may publish speaker and organiser profiles.
* Styles are added through WordPress's style queue; the door staff's Check-in menu sits with the other plugin menus.
* Accessibility: links in the admin use a darker blue (readable on the grey background too), and links inside text are underlined; cancelled attendees stay readable (greyed and struck through); the event filter on Orders has a label; tab rows are announced as tabs; the "Join the waiting list" button has stronger contrast; event list titles are headings at the right level (h2 under the page title).

= 0.25.0 =
* A shorter Event Tickets menu: pages that belong together share one entry and show as tabs. Guest list (Guest list, Waiting list); with ArtistLab Event Tickets Pro also Halls & categories (Halls, Seats, Categories) and Designs (Event pages, Tickets). Old links keep working.
* A hook when someone joins a waiting list (bfes_waitlist_joined), used by ArtistLab Event Tickets Pro's webhooks.

= 0.24.0 =
* Calendar view: `[bfes_calendar]`, the "Event calendar" block and Elementor widget. A month grid with every date of every event (several-day events on each day, a night out only on its evening, sold out marked); arrows load other months without reloading the page and work as plain links without JavaScript; a list of the days with events where the space is narrow; filter by category or city.
* FAQ per event: questions and answers in the event editor (with simple formatting and links), folded on the event page, as FAQPage structured data; shown in every design (also designs saved before); copied by Duplicate and to the dates of a repeating event.
* Partial refunds: on the order screen, refund single tickets (their price is suggested) or an amount, with a line for the buyer. The tickets are cancelled, their places go back on sale (and to the waiting list), the buyer gets an email; every refund is listed on the order; "Refund the rest" gives back what is left. Free orders: cancel single tickets. Stripe built in; PayPal with ArtistLab Event Tickets Pro 0.22.
* Fix: texts with quotation marks in the programme, checkout questions, FAQ and people's social links are saved correctly (and copied correctly by Duplicate and repeating events).

= 0.23.0 =
* Guest list and RSVP. A free ticket type can be set to "Approve each booking": the checkout button says "Send request", the places are taken at once, and the person gets their tickets only when you approve. Declining puts the places back on sale (and to the waiting list) and sends a short email, with your own line if you like.
* Event Tickets → Guest list: requests waiting (approve, decline, approve all; a count in the menu), and per event the guest list you keep: add one name or many at once (name, email, +guests), group them into lists, add a note for the door, email them their QR tickets. Guest list places have their own ticket type that is never on sale.
* Check-in: "Find a name" in the scanner checks in people from the guest list or without their ticket with one tap.
* Ticket page: holders of free tickets can give their place back ("Can't come?"); it goes back on sale or to the waiting list.
* The attendee list and CSV show the guest list; orders show "Waiting for approval" and "Declined".

= 0.22.0 =
* Repeating events. Under When & where → Repeats: every day, every week (on chosen weekdays), every month (same date or same weekday, e.g. the second Friday), every N days/weeks/months; ends never (dates are kept a year ahead), on a date or after a number of dates. Each date becomes its own event with its own tickets and stock, orders, attendee list and check-in, and its own address (/event/name-2027-03-14/).
* Saving the series updates all coming dates (texts, pictures, place, time, ticket types, checkout questions); sale periods move with each date; dates in the past are never changed. A single date can be edited on its own and then keeps its details. Dates can be left out from the list in the editor. Dates that drop out of the rule are removed unless someone has booked them.
* Event pages show the other dates; tickets pages have a date chooser. Event lists show a series once with its next date and "+ N more dates" (`[bfes_events dates="all"]` lists every date). The admin events list shows a series as one row with all its sales and a "Dates" view.
* The door scanner's event picker lists events that are coming or ended in the last 30 days; the orders filter shows each event's date.

= 0.21.0 =
* Checkout questions: in the event editor, under Questions, ask buyers things like dietary needs, T-shirt size or "I am over 18". Five answer types (short answer, long answer, one option, several options, tick box), required or optional, once per order or for every ticket. Checked in the browser and again on the server.
* The answers are on the order screen, under each name in the attendee list, in the attendee CSV (one column per question when the list is for one event) and in the "new order" email. They are part of the privacy export and are erased with the rest. Duplicating an event copies its questions.

== Upgrade Notice ==

= 0.27.0 =
My tickets works without WordPress accounts, and the Event Tickets menu is for Editors and Administrators.

= 0.26.0 =
New name: ArtistLab Event Tickets & Check-in. Your events, orders and settings are kept.
