<x-account-layout>
    <x-slot:title>Scan station: {{ $project->name }}</x-slot:title>
    <x-slot:heading>Scan station</x-slot:heading>
    <x-slot:lead>{{ $project->name }}. Download the list once, then scan with or without a signal: every scan is kept on this device until the server has it.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('verification.show', $project)">The project</x-ds.button></x-slot:actions>

    <div class="rg-page st" data-station data-project="{{ $project->getKey() }}" data-sync-url="{{ $syncUrl }}" data-manifest-url="{{ $manifestUrl }}" data-photo-url="{{ url('/verification/records') }}" data-max-items="{{ $maxItems }}">
        <noscript><x-ds.alert tone="crit">The scan station needs JavaScript. Turn it on for this site and reload.</x-ds.alert></noscript>

        <div class="st-bar" role="status" aria-live="polite" data-sync-bar>
            <span class="st-bar__state" data-net>Checking the connection</span>
            <span class="st-bar__count"><span data-pending>0</span> waiting to send</span>
            <span class="st-bar__count" data-last-sync></span>
            <x-ds.button type="button" variant="quiet" size="sm" icon="upload" data-sync-now>Send now</x-ds.button>
        </div>
        <div data-sync-alert></div>

        <x-ds.panel title="1. The list on this device">
            <p data-manifest-state class="ds-muted">Not downloaded yet. You need it to scan without a signal.</p>
            <progress class="vf-progress" value="0" max="100" hidden data-manifest-progress aria-label="Download progress"></progress>
            <div class="rg-actions"><x-ds.button type="button" icon="download" data-download>Download the list</x-ds.button></div>
        </x-ds.panel>

        <x-ds.panel title="2. Where are you?">
            <div class="rg-grid">
                <x-ds.select label="Department" name="st_department" id="st-department" placeholder="Any department" :options="$departments->pluck('name', 'id')->all()" hint="Narrows the checklist below." />
                <x-ds.select label="Location" name="st_location" id="st-location" placeholder="Choose where you are" :options="$locations" required hint="Everything you scan is recorded as found here." />
            </div>
        </x-ds.panel>

        <x-ds.panel title="3. Scan">
            <form class="st-scan" data-scan-form autocomplete="off">
                <div class="ds-field">
                    <label class="ds-field__label" for="st-code">Scan, or type the number on the label</label>
                    <input class="ds-input st-input" id="st-code" name="code" type="text" inputmode="text" autocapitalize="characters" autocomplete="off" spellcheck="false" enterkeyhint="go" aria-describedby="st-code-hint" disabled>
                    <p class="ds-field__hint" id="st-code-hint">A barcode or RFID reader types the code and presses Enter by itself.</p>
                </div>
                <div class="st-scan__buttons">
                    <x-ds.button type="submit" icon="search" data-lookup disabled>Look up</x-ds.button>
                    <x-ds.button type="button" variant="quiet" icon="scan" data-camera hidden>Use the camera</x-ds.button>
                    <x-ds.button type="button" variant="quiet" icon="sliders" data-serial hidden>Connect an RFID reader</x-ds.button>
                </div>
            </form>
            <div class="st-camera" data-camera-box hidden>
                <video playsinline muted data-camera-video aria-label="Camera view"></video>
                <x-ds.button type="button" variant="quiet" icon="close" data-camera-stop>Stop the camera</x-ds.button>
            </div>
            <p class="ds-muted" data-device-note></p>
        </x-ds.panel>

        <div class="st-result" data-result aria-live="polite" tabindex="-1"></div>

        <x-ds.panel title="Still to find here">
            <p class="ds-muted" data-todo-note>Choose a location and download the list to see what should be there.</p>
            <ul class="st-todo" data-todo></ul>
        </x-ds.panel>

        <x-ds.panel title="Kept on this device">
            <p class="ds-muted" data-queue-note>Nothing is waiting.</p>
            <ul class="vf-list" data-rejected></ul>
        </x-ds.panel>

        <template data-conditions>@foreach ($conditions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</template>
    </div>
</x-account-layout>
