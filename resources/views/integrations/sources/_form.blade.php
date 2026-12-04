@php($s = $source ?? null)
<div class="rg-grid">
    <x-ds.input label="Name" name="name" id="src-name" required maxlength="120" :value="old('name', $s?->name)" hint="Such as “Nightly ERP asset export”." />
    <x-ds.select label="Where from" name="driver" id="src-driver" required :options="['sftp' => 'An SFTP server', 'https' => 'An https export (an ERP link)']" :selected="old('driver', $s?->driver ?? 'https')" />
    <x-ds.select label="What the file holds" name="kind" id="src-kind" required :options="$kinds" :selected="old('kind', $s?->kind ?? 'asset_register')" />
    <x-ds.select label="Saved column mapping" name="template_id" id="src-template" :options="$templates" placeholder="None: a person chooses the columns" :selected="old('template_id', $s?->template_id)" hint="Save one on the Imports page. With one, the file is checked as soon as it arrives." />
    <x-ds.select label="How often" name="frequency" id="src-frequency" required :options="$frequencies" :selected="old('frequency', $s?->frequency ?? 'daily')" />
</div>
<fieldset>
    <legend>An https export</legend>
    <x-ds.input label="Address of the file" name="url" id="src-url" type="url" maxlength="500" :value="old('url', $s?->url)" hint="A full https:// address on a public host name, port 443 or 8443. Redirects are not followed." />
</fieldset>
<fieldset>
    <legend>An SFTP server</legend>
    <div class="rg-grid">
        <x-ds.input label="Host name" name="host" id="src-host" maxlength="190" :value="old('host', $s?->host)" hint="A public host name, not an IP address." />
        <x-ds.select label="Port" name="port" id="src-port" :options="[22 => '22', 2222 => '2222']" :selected="old('port', $s?->port ?? 22)" />
        <x-ds.input label="User name" name="username" id="src-username" maxlength="80" :value="old('username', $s?->username)" autocomplete="off" />
        <x-ds.input label="Full path of the file" name="remote_path" id="src-path" maxlength="300" :value="old('remote_path', $s?->remote_path)" hint="Such as /export/assets.csv. Only this one file is read." />
    </div>
    <x-ds.input label="Pinned host key" name="host_key" id="src-hostkey" maxlength="80" :value="old('host_key', $s?->host_key)" hint="The server's SHA256 fingerprint (ssh-keygen -lf), SHA256: and 43 characters. If the server ever shows a different key, nothing is fetched." />
</fieldset>
<fieldset>
    <legend>Signing in</legend>
    <x-ds.select label="Sign in with" name="auth" id="src-auth" :options="['password' => 'SFTP: a password', 'key' => 'SFTP: a private key', 'bearer' => 'https: a bearer token', 'none' => 'https: nothing']" :selected="old('auth', $s?->auth ?? 'none')" />
    <x-ds.textarea label="Password, private key or token" name="secret" id="src-secret" rows="3" autocomplete="off" :value="''" :hint="$s ? 'Stored encrypted and never shown again. Leave empty to keep the one saved.' : 'Stored encrypted and never shown again.'" />
</fieldset>
