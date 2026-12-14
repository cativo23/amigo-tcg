@php
    $termsVersion = config('amigotcg.terms.version');
    $termsEffectiveAt = config('amigotcg.terms.effective_at');
@endphp
@component('layouts.public', ['title' => 'Terms of use', 'description' => 'The rules for using '.config('brand.name').': your account, your content, what is not allowed and how reports are handled.'])
<article class="nw-wrap nw-legal py-10">
    <p class="nw-eyebrow">{{ config('brand.name') }} · legal</p>
    <h1 class="nw-display nw-h1 nw-h1--sm">Terms of use</h1>
    <p class="nw-legal-meta">
        Version {{ $termsVersion }}@if ($termsEffectiveAt) · in effect from {{ \Illuminate\Support\Carbon::parse($termsEffectiveAt)->translatedFormat('j F Y') }}@endif
    </p>

    <p>{{ config('brand.name') }} is a small, independent collection tracker run by one person, Carlos Cativo (“I”). By creating an account you agree to these terms; the signup form records which version you accepted and when. How your data is handled is covered separately in the <a href="{{ route('privacy') }}">privacy policy</a>.</p>

    <h2>A free beta</h2>
    <p>The app is a free beta. It will change, and features may be added, altered or removed. I may also pause or end the service; if I do, I’ll email members at least 30 days before so you can download your collection (CSV export; photos are not included).</p>

    <h2>Your account</h2>
    <ul>
        <li>You must be at least 13 to create an account, and have a parent’s or guardian’s permission if you’re under 18 or the age of majority where you live.</li>
        <li>Use an email address you control. I may ask you to confirm it, and some features stay locked until you do.</li>
        <li>Keep your password to yourself; you are responsible for what happens under your account. One person, one account.</li>
        <li>Pick a username that doesn’t impersonate anyone or break the rules below — it becomes a public web address.</li>
        <li>You can delete your account at any time from your Profile.</li>
    </ul>

    <h2>Your content</h2>
    <p>The notes, photos and decks you add stay yours. You let me store, back up, process and display them only to run the service: notes and photos on your pages, and publicly only while your collection is public; decks only to you. This permission ends when you delete the content or your account, apart from copies that remain for a short time in routine logs and backups (see the privacy policy).</p>
    <p>Only upload photos you took or have the right to use. Photos can be JPEG, PNG or WebP, up to 5&nbsp;MB, and are stored at unguessable web addresses — anyone who already has a photo’s exact address can still open it. I don’t review content before it appears; I act on reports (below).</p>

    <h2>What is not allowed</h2>
    <p>Don’t post, upload or link to anything that:</p>
    <ul>
        <li>is illegal where you live or in the European Union, or encourages illegal activity;</li>
        <li>sexualises or endangers minors in any way — I remove it at once, delete the account and report it to the authorities;</li>
        <li>is sexual, pornographic or shows nudity;</li>
        <li>is hateful, harassing, threatening or bullying, or attacks people for who they are;</li>
        <li>shows graphic violence or gore;</li>
        <li>infringes someone else’s copyright, trademark or other rights, or is a photo you have no right to use;</li>
        <li>shares someone else’s personal information (addresses, phone numbers, documents) without their consent;</li>
        <li>impersonates a person, a company or the service;</li>
        <li>is spam, advertising, a scam, or links to malware or phishing;</li>
        <li>has nothing to do with your collection (a card photo must show cards, a sealed product or your collection).</li>
    </ul>

    <h2>Reporting content</h2>
    <p>If you see something on {{ config('brand.name') }} that breaks these terms or the law, write to <a href="mailto:admin@cativo.dev">admin@cativo.dev</a> (members can also use Feedback in the top bar). You don’t need an account. Please include:</p>
    <ul>
        <li>the exact web address of the page or photo;</li>
        <li>what is wrong with it and, if you think it is illegal, which law it breaks;</li>
        <li>for a copyright or trademark complaint: what work or mark is yours, and a statement that you own it or act for the owner;</li>
        <li>your name and email, so I can tell you what I decided (you can stay anonymous for content that sexualises minors).</li>
    </ul>
    <p>I confirm a report within 7 days and decide on it as fast as I can. Clearly illegal or harmful content may be removed at once, before I finish looking at the report. I tell the person who reported it what I decided. Knowingly false or abusive reports are ignored, and repeating them can get your account suspended.</p>

    <h2>Removing content and accounts</h2>
    <p>I may remove any content, and suspend or delete any account, that breaks these terms or the law. A suspended account cannot sign in and its public page is hidden. When I act on something of yours I email you what I did, which rule it broke and why, unless the law forbids telling you or doing so puts someone at risk. You can reply within 14 days to explain or object. If I got it wrong, I lift the suspension; a removed photo cannot be recovered, so you can upload it again.</p>
    <ul>
        <li>A first ordinary breach: the content is removed and you get a warning.</li>
        <li>Repeated breaches: your account is suspended, and deleted if they continue.</li>
        <li>Serious breaches (content that sexualises minors, threats, illegal content shared on purpose): the content is removed and the account suspended at once, without a warning, and deleted once the 14 days to object have passed.</li>
    </ul>
    <p>Apart from those serious cases, before I suspend or delete an account I’ll email you, explain why and give you a chance to respond and export your data.</p>

    <h2>Prices are references, not appraisals</h2>
    <p>Card data and artwork come from tcgdex. Market prices are TCGplayer’s, in US dollars, read through tcgdex and tcgcsv or entered by hand, and are refreshed on a daily schedule. They can be wrong, late or missing. Don’t rely on them alone to buy, sell, insure or trade.</p>

    <h2>Acceptable use</h2>
    <p>Don’t try to break, overload or scrape the service, create accounts automatically or in bulk, get around limits or checks, access other people’s accounts, or use it to send spam or abuse.</p>

    <h2>Ownership and card images</h2>
    <p>The app’s code, design and name belong to me. Pokémon and all related names and artwork belong to Nintendo, Creatures, GAME FREAK and The Pokémon Company; {{ config('brand.name') }} is not affiliated with or endorsed by any of them. Card images are shown only to identify cards; rights holders can contact me to have them removed.</p>

    <h2>No guarantees, and limits on liability</h2>
    <p>The service is provided free and “as is”, without guarantees that it will be available, error-free or keep your data. There are currently no off-site backups, so keep your own copy (the CSV export) of anything that matters to you.</p>
    <p>Nothing in these terms limits liability for death or personal injury caused by negligence, for intent or gross negligence, or any liability that cannot be limited by law, including your statutory rights as a consumer. Otherwise, as far as the law allows, I’m not liable for lost data, lost profits, or decisions based on the prices shown, nor for content other members post.</p>

    <h2>Governing law and disputes</h2>
    <p>These terms are governed by the laws of El Salvador, and the courts of San Salvador have jurisdiction. If you are a consumer in the EU, you keep the protection of the mandatory laws of the country where you live and may also bring proceedings in its courts. Please contact me first at <a href="mailto:admin@cativo.dev">admin@cativo.dev</a> — most problems can be solved that way.</p>

    <h2>Changes</h2>
    <p>If I change these terms in a way that matters, I’ll give them a new version and email members at least 30 days before the change takes effect. If you keep using the service after that date, you accept the new version, and I record that. If you don’t agree, you can export your data and delete your account before then.</p>

    <h2>The rest</h2>
    <p>If any part of these terms is unenforceable, the rest still applies. These terms and the privacy policy are the whole agreement between us about the service.</p>
</article>
@endcomponent
