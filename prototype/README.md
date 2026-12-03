# Dot.Assets — browser prototype

Asset verification, reconciliation and support management, built with plain HTML, CSS and JS. There is no build step and no backend. All data is kept in the browser's `localStorage`.

## Run

```bash
python3 -m http.server 8765 --directory Dot.Assets
```

Then open http://localhost:8765. Opening `index.html` directly also works. To act as a different role, use the **Signed in as** picker in the top bar.

## 5-minute demo

1. **Reconcile.** Sign in as Nomvula (Finance). Go to Reconciliation → Import → **Load test register**, then validate → approve. Run reconciliation. The test file has known differences planted in it (values, cost centres, missing rows, a disposed asset, a duplicate and an invalid row). The engine finds each one.
2. **Resolve an exception.** Open a *financial value* exception, propose "Update register" and submit it. Then switch to Pieter (Asset Manager) and approve it. Afterwards, open the asset's audit trail to see the before and after values.
3. **Verify in the field.** Sign in as Sipho (Verification Officer). Go to Verification → Scan station, pick a location, and type or scan a barcode, for example `60090000011`. Tick **Work offline**, submit, then untick it to watch the queue sync.
4. **Escalate a support call.** Log a call, then assign it, start it, escalate it to L2, resolve it, and get the requester to confirm. The SLA clock follows business hours and public holidays, and the reference number stays the same throughout.
5. **Govern.** Sign in as Dr Cele (Executive) to see the governance dashboard. As an Auditor, use Audit trail → **Verify integrity** to check the hash chain.

## What is real vs what needs the server

**Real in the prototype:**
- RBAC with department and cost-centre scoping
- Segregation of duties
- Hash-chained audit log
- Import validation (all-or-nothing)
- Matching engine and GL/AFS/additions reconciliation
- Exception workflow
- Lifecycle approvals
- Offline queue and sync engine
- Business-hours SLA engine
- RFC/UAT gates
- Timesheet utilisation
- Report builder with CSV/XLSX/print export
- Data-quality score
- Backup and restore with chain verification

**Scanners:**
- Any HID-mode barcode or RFID reader works.
- Camera scanning uses `BarcodeDetector` (Chrome, Edge, Android).
- Serial RFID readers use Web Serial.

**Needs the Laravel backend**, as listed on System health:
- Real authentication and MFA
- REST API and webhooks
- ERP/SFTP scheduled imports
- Email and SMS
- Multi-user shared data (the prototype is single-browser)

Admin → Data → Reset restores the sample organisation.

## Shared version

It is published at https://claude.ai/artifact/KwPTX2A4BCeou3NF1RWAo6. To republish after editing:

```bash
python3 Dot.Assets/build-artifact.py <scratch>/dot-assets.html
```

Then publish that file to the same URL. Inside the claude.ai viewer, exports go through the viewer's save prompt. Camera and serial scanning are switched off there because the viewer blocks those devices, and Print is not offered because the viewer blocks printing.
