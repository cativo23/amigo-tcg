@component('layouts.public', ['title' => 'Privacy policy', 'description' => 'What '.config('brand.name').' collects, why, where it lives, and how to get it out or delete it.'])
<article class="nw-wrap nw-legal py-10">
    <p class="nw-eyebrow">{{ config('brand.name') }} · legal</p>
    <h1 class="nw-display nw-h1 nw-h1--sm">Privacy policy</h1>
    <p class="nw-legal-meta">Last updated December 2026</p>

    <p>{{ config('brand.name') }} is a small, independent Pokémon TCG collection tracker run by one person, Carlos Cativo (“I”), from El Salvador. I am the controller of the data described here. This page explains what the app stores about you, why, and what you can do about it. It is written to meet the EU General Data Protection Regulation (GDPR) as well as Salvadoran law, since anyone can visit the public galleries.</p>

    <h2>What I collect</h2>
    <ul>
        <li><strong>Your account:</strong> name, username, email address, and your password (stored only as a one-way hash, never readable). Name, email and password are needed to have an account.</li>
        <li><strong>Your collection:</strong> the cards you add and everything you enter about them — variant, condition, grade, quantity, notes and photos. Location and other details your phone embeds in a photo (such as the device and when it was taken) are removed before the photo is stored; only its rotation and colour profile are kept.</li>
        <li><strong>Your wishlist:</strong> the cards you mark as wanted, the print you chose and any target price you set.</li>
        <li><strong>Your sales and trades log:</strong> for each copy you record as sold or traded, the card and its details, how many, the price if you give one, the date, and anything you type about who got it and any note. Only you can see it.</li>
        <li><strong>Master sets:</strong> which sets you count as master sets. Your public set pages show it.</li>
        <li><strong>Invites:</strong> the email address an invite was created for, and who created, accepted or revoked it. The invited address receives the invite by email, once when it is created and again only if staff resend it; nothing else is sent to it unless an account is created.</li>
        <li><strong>Terms acceptance:</strong> which version of the terms of use you accepted, when, and whether at signup or by notice (members who joined earlier accept a new version by its email notice).</li>
        <li><strong>Reports about content:</strong> when anyone (with or without an account) reports something to admin@cativo.dev, the report as sent: usually a name, an email address, the web address reported and the reason. When I remove something of yours, the email I send you about it and your reply.</li>
        <li><strong>Photo reports sent with the Report photo link:</strong> which photo was reported, the reason picked, the note and the email address if you gave them, your account if you were signed in, and when. Your IP address is not stored with the report. The photo’s owner never sees who reported it.</li>
        <li><strong>Feedback you send:</strong> your message, its type, your username and email, and the page you were on.</li>
        <li><strong>Cookies:</strong> a session cookie and a security (CSRF) cookie, plus — only if you tick “Remember me” — a login cookie that lasts up to about 400 days; and, only if the age check at signup fails, a cookie that blocks another attempt (see “Children”). All are strictly necessary for the app to work, so no consent is asked. Your light/dark theme choice is saved in your own browser only.</li>
        <li><strong>Error and debug records:</strong> see “Where your data lives” below.</li>
    </ul>
    <p>There is no advertising, no analytics and no tracking across other sites. No automated decisions are made about you.</p>

    <h2>Why, and on what legal basis</h2>
    <ul>
        <li>To run your account and show your collection — <em>performance of the service you signed up for</em>.</li>
        <li>To keep the app secure and fix errors — <em>legitimate interest</em> in a working, safe service.</li>
        <li>To read and answer your feedback — <em>legitimate interest</em>, and your choice to send it.</li>
        <li>To record which terms you accepted and to handle reports about content — <em>legitimate interest</em> in being able to show what was agreed and to keep the service lawful and safe.</li>
    </ul>

    <h2>Children</h2>
    <p>At signup you enter your birth month and year. It is only used to check your age at that moment and is not stored. If the check fails, a cookie means you can’t sign up from that browser for a year. You must be at least 13 to create an account, and have a parent’s or guardian’s permission if you’re under 18 (confirmed with a checkbox at signup). If I learn that an account belongs to someone younger than 13, or to a minor without that permission, I’ll delete it. A parent or guardian can ask me to at <a href="mailto:admin@cativo.dev">admin@cativo.dev</a>.</p>

    <h2>Public and private</h2>
    <p>Every account with a username has a page at <code>/your-username</code>. Your collection starts <strong>private</strong>: the page then shows only your username and name, and no cards. If you switch it to <strong>public</strong> (on My Collection), anyone can see your cards, their values and your activity there. You can switch back to private at any time.</p>
    <p>Card photos are stored at long, unguessable web addresses. They are only linked from your page while your collection is public, but anyone who already has a photo’s exact address could still open it.</p>
    <p>Your wishlist is private unless you publish it on the Wishlist page. A published one shows anyone each card you are still looking for, its print, its current price and the total. Target prices are never shown to anyone else. You can make it private again at any time.</p>

    <h2>Where your data lives, and who else touches it</h2>
    <ul>
        <li><strong>Hosting:</strong> the app, its database and your photos run on a server rented from Hetzner Online GmbH in Nuremberg, Germany (EU).</li>
        <li><strong>Email:</strong> feedback and account emails (such as email address confirmations, password resets and invitations) are sent through Resend, Inc., in the United States.</li>
        <li><strong>Signup check:</strong> when signup is open to everyone, the signup form runs Cloudflare Turnstile (Cloudflare, Inc., in the United States) to tell people from scripts. Your browser loads it from Cloudflare, which receives your IP address and browser details such as its user agent; the app sends Cloudflare the check’s answer and your IP address to confirm it. Cloudflare says it uses these only to detect bots, not to identify, profile or target anyone.</li>
        <li><strong>Error reports:</strong> when something breaks, a report goes to a self-hosted Bugsink instance on my own server infrastructure. It includes the request that failed, which can contain other things you typed.</li>
        <li><strong>Debug records:</strong> a short-lived log of failed requests and errors, which can include your IP address, account name and email, and the request details. It is deleted within 3 days. Passwords you type are masked before either record is kept.</li>
        <li><strong>Card data and artwork:</strong> card images load directly from tcgdex (<code>assets.tcgdex.net</code>) and, for the few cards tcgdex has no image for and for pattern reverses in a master set, from TCGplayer (<code>tcgplayer-cdn.tcgplayer.com</code>), so your browser contacts their servers and they see your IP address.</li>
    </ul>
    <p>Where data goes to the United States (Resend, Cloudflare), the transfer relies on the EU–US Data Privacy Framework or the provider’s Standard Contractual Clauses. I don’t sell or share your data with anyone else.</p>

    <h2>How long I keep it</h2>
    <ul>
        <li>Your account and collection: until you delete them.</li>
        <li>Sales and trades records: until you delete them or your account.</li>
        <li>A login session: up to a year unless you log out; the “Remember me” cookie up to about 400 days.</li>
        <li>Request limits: to slow down scripts, the app counts signup, password-reset, confirmation-email and photo-report requests per IP address for up to an hour, then forgets them. To ignore a repeated report of the same photo, it also keeps a one-way code made from your IP address and that photo for a day.</li>
        <li>Debug records: deleted within 3 days. Error reports: kept only as long as needed to fix the problem.</li>
        <li>Feedback emails: kept in my inbox for as long as needed to follow up.</li>
        <li>Reports and the emails about them: kept in my inbox for as long as needed to handle them and any objection.</li>
        <li>A photo report sent with the Report photo link: kept until 90 days after I decide on it, then deleted. It goes at once if the reported copy or its owner’s account is deleted.</li>
        <li>An invite nobody accepted: deleted within 31 days of expiring or being revoked. An accepted invite is deleted with the account it created.</li>
        <li>Password reset links: expire after an hour and are deleted within a day.</li>
        <li>Emails the app sends (invites, email address confirmations, password resets, feedback): the email provider keeps a copy for 30 days.</li>
        <li>Backups: a copy of the database and your photos is taken every night and kept on the same server for 5 days, then deleted. It exists only to recover from a mistake or a failure, and is not used for anything else.</li>
        <li>If staff remove a photo, or suspend or delete an account: a record of that, holding the account’s internal number but not its name or email, kept for a year.</li>
    </ul>

    <h2>Your rights</h2>
    <p>You can, at any time:</p>
    <ul>
        <li><strong>Get a copy</strong> of your collection — “Export CSV” on My Collection downloads every card with all its details (photos are not included), and “Export CSV” on Sales downloads your sales and trades records.</li>
        <li><strong>Correct</strong> your details on your Profile, your cards on My Collection, and your sales and trades records on Sales.</li>
        <li><strong>Delete your account</strong> from your Profile. This immediately and permanently removes your account, your whole collection with its notes and photos, your sales and trades log, and the invite you signed up with. Copies in short-lived debug records and error reports expire on the schedule above, and your data is gone from the nightly backups within 5 days. If a backup ever has to be restored in that time, I delete your account again.</li>
        <li><strong>Ask</strong> for access to what I hold about you, or for restriction or portability of it; object to how it’s used; or withdraw a choice such as making your collection public.</li>
        <li><strong>Complain</strong> to your local data protection authority.</li>
    </ul>
    <p>I reply to requests within one month. If a breach puts your data at risk, I’ll tell you without undue delay.</p>

    <h2>Contact</h2>
    <p>Write to <a href="mailto:admin@cativo.dev">admin@cativo.dev</a>, or use “Feedback” in the app’s top bar while logged in.</p>

    <h2>Changes</h2>
    <p>If this policy changes in a way that matters, I’ll update the date above and email members.</p>
</article>
@endcomponent
