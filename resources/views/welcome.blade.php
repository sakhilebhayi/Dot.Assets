<x-app-layout>
    <x-slot:title>Asset register, verification and reconciliation</x-slot:title>
    <x-slot:description>One register of what the organisation owns, checked against the floor and the ledger, with every change recorded.</x-slot:description>
    <x-slot:head>
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="Dot.Assets">
        <meta property="og:title" content="Dot.Assets: know what you own, where it is, and who answers for it">
        <meta property="og:description" content="One register of what the organisation owns, checked against the floor and the ledger, with every change recorded.">
        <meta property="og:url" content="{{ url('/') }}">
        @include('partials.share-image')
    </x-slot:head>

    <div class="cr-page">
        <section class="cr-hero" aria-labelledby="home-h">
            <div>
                <h1 id="home-h">Know what you own, where it is, and who answers for it.</h1>
                <p>Dot.Assets keeps one register, checks it against what is on the floor and what the ledger says, and records who changed what, when and why. Nothing is overwritten without a trace.</p>
                <div class="cr-hero__actions">
                    <x-ds.button :href="\App\Support\CentralSignIn::login()" icon="arrow-right">Sign in with InfoDot</x-ds.button>
                </div>
            </div>
            <dl class="cr-status" aria-label="What Dot.Assets holds">
                <dt>In the register</dt>
                <dd>Assets with their locations and responsible people, movements, disposals, maintenance, contracts and documents.</dd>
                <dt>Checked against</dt>
                <dd>What is on the floor and what the ledger says, with every difference sent to a person to settle.</dd>
            </dl>
        </section>

        <section aria-labelledby="loop-h">
            <h2 class="cr-section-h" id="loop-h">Every change passes the same nine steps</h2>
            <ol class="cr-loop">
                <li><b>Import</b><span>from finance or an asset system</span></li>
                <li><b>Validate</b><span>all rows, or none</span></li>
                <li><b>Verify</b><span>scan it where it stands</span></li>
                <li><b>Reconcile</b><span>register, ledger, statements</span></li>
                <li><b>Exception</b><span>every difference named</span></li>
                <li><b>Approve</b><span>by someone else</span></li>
                <li><b>Audit</b><span>who, what, before, after</span></li>
                <li><b>Report</b><span>for the people who decide</span></li>
                <li><b>Export</b><span>to the systems that need it</span></li>
            </ol>
        </section>

        <section class="cr-bays" aria-label="What the platform covers">
            <div class="cr-bay"><h2>Register</h2><p>One record per asset, with its lifecycle, responsible person, cost centre and location.</p></div>
            <div class="cr-bay"><h2>Verification</h2><p>Field staff scan barcodes or RFID tags, confirm condition and location, and work offline when the signal drops.</p></div>
            <div class="cr-bay"><h2>Reconciliation</h2><p>Register against ledger, against annual statements, against new additions, with every exception routed to a person.</p></div>
            <div class="cr-bay"><h2>Support</h2><p>Incidents, changes and releases with service levels measured in business hours.</p></div>
        </section>
    </div>
</x-app-layout>
