# P3: verification projects, scan station and offline sync

Phase P3 of `docs/ROADMAP.md`: check that the register matches the world. A project names what to check and who checks it; verifiers scan on a phone or with a reader, with or without a signal; everything that disagrees with the register becomes a finding that someone else decides. Nothing here is a placeholder: every screen has a working backend, tests and an audit record behind it.

## What shipped

- **Projects.** A project has a name, a period and a scope: a department, a cost centre and/or a location (a location takes everything inside it, up to five levels); no scope means the whole register. Archived, retired and disposed assets are never in scope. The states are draft, active and closed (a golden test pins the table). A draft can be changed; a running project keeps its scope and dates. Starting needs at least one verifier and something to verify; the size of the scope is recorded at the start and at the close.
- **Verifiers.** Only people whose role allows scanning can be named. A verifier sees and opens only the projects they are named on, and only while a project runs can they scan in it.
- **The scan station.** A phone-first page: the list on this device, where you are (department, location), the scan box, and a checklist of what should be there and has not been scanned. A barcode or RFID reader that types works as it is; the camera works where the browser has `BarcodeDetector` (Chrome, Edge, Android); an RFID reader on a serial port works where the browser has Web Serial and is optional. Typing the number is always possible.
- **Offline.** The list of assets is downloaded in pages into the device's own database. Every scan is written to the device first, with a key made on the device, and sent when the server can be reached; a lost connection, a closed tab or a dead battery loses nothing. The bar says whether the device is online and how many scans are waiting. A rejected scan is kept on the device with its reason and shown, never thrown away. A service worker (scope `/verification/`) lets the station page and its scripts open with no signal; it never touches the data endpoints.
- **The server decides.** Each scan is judged alone, in its own transaction, with its own verdict (`recorded`, `duplicate` or `rejected` with a reason). The key makes a replay harmless. The server looks the code up itself (number, barcode or RFID tag, organisation scoped): a code it does not know is recorded as "found, not in the register" whatever the device thought; a code two assets share is refused, not guessed. The newest scan of an asset is the current one by when it was made, not by when it arrived, so a late replay from another device cannot push a newer result aside. Older records are kept.
- **Findings.** Typed: not found, never scanned, found but not registered, found in a different place, condition differs, different responsible person, outside the project's scope, register changed since the list was downloaded, retired or disposed asset found. The register is never changed by a scan.
- **Deciding.** Someone who did not make the scan accepts a finding or resolves it with a reason. Accepting a place, a condition or a responsible person changes the register through `AssetChanges`, the one writer, with the person who accepted it as the approver, source `verification:<project>`, a history row and an audit entry; accepting "not found" or "never scanned" marks the asset Missing. Accepting a find that is not in the register records it and changes nothing (registering it is a normal, approved creation). A change is refused if the register has moved on since the finding.
- **Closing and approving.** Closing is final: scans stop, and every asset in scope that nobody scanned becomes a "never scanned" finding. The results are approved by someone who did not start, close, get named on or scan in the project, once every finding is decided.
- **Photographs.** Up to four per scan, JPEG, PNG or WebP identified by content, re-encoded as a plain JPEG (every metadata block, including the position, is dropped; sideways phone pictures are turned upright first), at most 2000 px a side and 8 MB in, kept on the private disk, read only through a signed address that expires in ten minutes and only by someone who may see the project. The same picture sent twice is kept once. They are sent after the scan, so a picture can follow a scan by hours.
- **Close-out report.** A page and a CSV (spreadsheet formulas defused): in scope, present, not found, never scanned, found elsewhere, not in the register, condition of what was found, findings by state, and who scanned how much; one line per current scan and per asset never scanned.
- **Permissions.** `verification.view`, `.manage`, `.perform`, `.review`, `.report` (golden files updated).
- **Audit.** `verification.project.created`, `updated`, `verifiers_changed`, `activated`, `closed`, `reviewed`; `verification.record.recorded` (per scan); `verification.discrepancy.accepted` and `resolved`; `verification.photo.added`; `verification.report.exported`.

## Verified

- PHPUnit: 454 tests on SQLite (3 skipped, inherited), 53 of them for verification (state machine golden, idempotent and out-of-order replay, partial-failure batch, every kind of finding, conflict flagging, the server's own lookup, organisation isolation, verifier scoping, decisions and segregation, photographs with a real Exif block, signed access, the CSV).
- `node --test tests/js/*.test.mjs`: 8 tests of the station's browser-free logic; they run as their own CI job.
- Pint, PHPStan level 5 against an empty baseline.
- The signed-in smoke opens the new pages as the right people (and refuses the others).
- The accessibility sweep drives the station in a real browser at 1440, 768 and 390 px in light and dark: download the list, choose a place, look up a registered code, record a scan **with the network switched off** (the bar says offline and one is waiting), switch the network back on (it is sent and the count returns to zero), then look up an unknown code. Each state gets axe (WCAG 2.2 A/AA) and a sideways-scroll check, and a console error fails the run. 264 states, 0 violations.
- `impeccable detect` on the new views and styles reports nothing.

## Hardware and browser assumptions

- **Barcode and RFID readers that type** (the great majority: they act as a keyboard and press Enter) work in every browser, with no setup. This is the supported path.
- **Camera scanning** needs `BarcodeDetector`: Chrome, Edge and Chrome on Android. Safari and Firefox do not have it; the button is hidden there and typing still works. The Permissions-Policy now allows the camera for this origin only.
- **Serial RFID readers** need Web Serial (Chrome and Edge on a computer). The reader is assumed to send one tag per line at 9,600 baud; a different reader needs a settings field (not built).
- A device must open the station **once with a signal** to keep it for offline use.

## Manual checklist for a device (what a test run cannot cover)

1. Open the station on the phone while online, download the list, choose a place. Switch on flight mode, reload the page: it still opens.
2. Scan three assets in flight mode. The bar says offline and 3 waiting. Close the browser completely and open the station again: still 3 waiting.
3. Switch the signal back on: they send within seconds (or press Send now); the count returns to 0; the project page shows them.
4. Take a photograph in flight mode with a scan; after the signal returns, open the project and check the photograph is there.
5. Scan the same asset twice: the second time the card says it replaces the first.
6. Scan a code that is not in the register: the card says so and the finding appears on the project.
7. In bright sunlight, read the scan box, the card and the buttons without shading the screen.
8. With a hardware reader: focus is in the scan box after every scan; two quick scans in a row both arrive.
9. Camera: the camera opens, a barcode in good light is read once (not repeatedly), Stop camera releases it (the camera light goes out).
10. Sign out in another tab, then scan: the page says the sign-in has expired and that nothing is lost; sign in again and the waiting scans go.

## Deferred

| What | Why | Phase |
| --- | --- | --- |
| E-mail or in-app notice to a verifier or supervisor | Notifications arrive with P9 | P9 |
| Verification fields on the asset page (last verified, by whom) and the "stale" data-quality check | Needs a read model across projects; the history is all there | P5 (movement and condition) |
| Findings feeding the reconciliation exceptions | P4 will read `verification_discrepancies` | P4 |
| A setting for a serial reader's speed and format | Needs a real reader to test against | P9 |
| Offline use of the station in Safari for iOS beyond the page itself | Safari clears site data after a week without a visit; the page says the list must be downloaded again | not planned |
| Re-assigning a finding to a different asset | Verify again instead; the older record is kept | not planned |

## Owner items

- Decide how long scan records, photographs and rejected scans are kept (they are evidence, so nothing is deleted today).
- Confirm that photographs may be taken of assets where people appear in the background (POPIA): a note on the station may be wanted.
- The same as before: host `.env`, subdomain, `ECOSYSTEM_SECRET_ASSETS`, the `assets` key in `backups.yml`, and approved legal text.
