# User acceptance testing (UAT)

This is the formal acceptance framework (spec sections 50 and 51). It has three parts: **what is accepted** (twenty scenarios, each with acceptance criteria), **how it is shown** (an automated test for every scenario that runs on every change, and a manual walk-through on a real host before go-live), and **who signs it off**.

## How a scenario is accepted

1. **Automated evidence.** Each scenario has one test in `tests/Feature/Acceptance/`, named `test_scenario_NN_...`. It drives the application the way the role would (the web form, the page, or the service the page calls), asserts the acceptance criteria below and fails if any is not met. `tests/Feature/Acceptance/UatDocumentTest.php` fails if this document and the tests drift apart, so a scenario cannot be dropped or renamed unnoticed. They run in CI on SQLite and PostgreSQL.
2. **Manual walk-through.** Before go-live, the named acceptance owner does each scenario once on the real host, with real people in their real roles, using the "Walk it" steps, and signs the table at the end. Automated tests prove the rules; the walk-through proves the host (mail, cron, queue worker, certificate, InfoDot sign-in) is set up so the rules reach people.
3. **Evidence kept.** The CI run for the release commit, the signed table, and the audit-trail export of the walk-through (Audit, Export) are filed together.

**What the scenario tests do and do not prove (independent review, 2026-12).** Most scenario tests call the service the page calls, so they prove the rules, not the web layer. The front door is covered separately, and the tests say so by name: `HttpImportScenarioTest` (scenario 2, approval step), `HttpVerificationScenarioTest` (scenario 4, approval step), `HttpMovementScenarioTest` (scenario 5, request and decision), and scenario 1 and parts of 3, 10, 11 and 18 go through the pages themselves. The "who may not approve" refusals assert the exact refusal and the changed-nothing result (not "any exception"), and each refusal branch of the verification rule is pinned by its own test (`test_nobody_who_took_part_in_a_project_can_approve_its_results_whatever_their_role`, `test_the_scanner_alone_is_refused_even_after_being_taken_off_the_project`), checked by mutation: removing the rule, or any one of its branches, fails a test. The acceptance suite alone would not notice tenant scoping being removed; that is the job of `tests/Feature/Security` (`TenantIsolationTest`, `AuthorisationMatrixTest`, `NarrowedRoleDoorsTest`), which runs in the same CI job. The manual walk-through below remains the proof for the host.

Run the automated scenarios on their own:

```bash
php vendor/bin/phpunit tests/Feature/Acceptance
```

## The twenty scenarios

| # | Scenario | Who | Automated test |
| --- | --- | --- | --- |
| 1 | Create asset | Asset manager, then a second person approves | `RegisterScenariosTest::test_scenario_01_create_asset` |
| 2 | Import asset register | Asset manager uploads, finance manager approves | `RegisterScenariosTest::test_scenario_02_import_asset_register` |
| 3 | Scan asset | Verification officer | `VerificationScenariosTest::test_scenario_03_scan_asset` |
| 4 | Verify asset | Verification officer, asset manager, an independent supervisor | `VerificationScenariosTest::test_scenario_04_verify_asset` |
| 5 | Move asset | Requester, approver, receiver | `MovementScenarioTest::test_scenario_05_move_asset` |
| 6 | Reconcile asset | Preparer | `ReconciliationScenariosTest::test_scenario_06_reconcile_asset` |
| 7 | Identify exception | Preparer | `ReconciliationScenariosTest::test_scenario_07_identify_exception` |
| 8 | Resolve exception | Preparer proposes, approver decides | `ReconciliationScenariosTest::test_scenario_08_resolve_exception` |
| 9 | Approve reconciliation | Approver (not the preparer) | `ReconciliationScenariosTest::test_scenario_09_approve_reconciliation` |
| 10 | Generate report | Any report reader | `ServiceScenariosTest::test_scenario_10_generate_report` |
| 11 | Create incident | Requester, service desk | `ServiceScenariosTest::test_scenario_11_create_incident` |
| 12 | Escalate incident | Service desk to second line | `ServiceScenariosTest::test_scenario_12_escalate_incident` |
| 13 | Resolve incident | Service desk, requester confirms | `ServiceScenariosTest::test_scenario_13_resolve_incident` |
| 14 | Measure SLA | System, read by the executive | `ServiceScenariosTest::test_scenario_14_measure_sla` |
| 15 | Create RFC | Engineer | `ServiceScenariosTest::test_scenario_15_create_rfc` |
| 16 | Perform UAT | Release manager, tester | `ServiceScenariosTest::test_scenario_16_perform_uat` |
| 17 | Approve deployment | Two executives, not the tester | `ServiceScenariosTest::test_scenario_17_approve_deployment` |
| 18 | Audit activity | Auditor | `ServiceScenariosTest::test_scenario_18_audit_activity` |
| 19 | Generate quarterly SLA report | Executive, a second executive signs | `ServiceScenariosTest::test_scenario_19_generate_quarterly_sla_report` |
| 20 | Submit timesheet | Engineer, an executive approves | `ServiceScenariosTest::test_scenario_20_submit_timesheet` |

## Acceptance criteria and the manual walk

Each block gives the criteria the test asserts (the scenario is accepted only if all hold) and the steps for the walk-through on the host.

### 1. Create asset
- **Criteria.** The asset is saved with money held in cents and a number made by the system. It waits for a *second* person: its creator cannot approve it. After approval it shows on the register with its history. The creation is on the audit trail and the chain verifies.
- **Walk it.** Assets, New asset, fill the form, save. Sign in as someone else with approval rights, Approvals, approve. Open the asset and read History.

### 2. Import asset register
- **Criteria.** A spreadsheet is uploaded, mapped and checked; nothing is imported until it is approved; the person who submitted it cannot approve it; approval makes assets in one step; a rollback withdraws exactly what the import added (the history stays).
- **Walk it.** Imports, New import, choose the real register file, map columns, read the report, submit; a second person approves; check the register; roll back a test batch.

### 3. Scan asset
- **Criteria.** The asset is identified from the code alone and the register's own answers are returned; the same scan sent twice is stored once; a code nobody has is kept as an *unregistered* finding.
- **Walk it.** Verification, open a project, Scan station; scan a barcode with the phone camera and with the handheld reader; scan one that is not in the register; switch the phone to flight mode, scan, reconnect and watch it sync.

### 4. Verify asset
- **Criteria.** Closing the project turns every asset never scanned into a finding; results cannot be approved while any finding is open; a person who scanned cannot approve; an independent supervisor decides each finding, and a decision that changes the register goes through the register's one writer with a full trail.
- **Walk it.** Close the project, decide each finding, approve as someone who did not take part.

### 5. Move asset
- **Criteria.** Requested with a reason, approved by someone else, dispatched, scanned at the other end and confirmed there. The register does not change until the receiving end confirms; then location and custodian change together and the old ones are remembered.
- **Walk it.** Movements, New movement; approve; dispatch; scan at the destination; complete; read the asset's history.

### 6. Reconcile asset
- **Criteria.** A run compares the physical register with the financial register and keeps its rules and numbers as a record that cannot be altered afterwards.
- **Walk it.** Import the financial register, Reconciliation, Start a run, read the summary.

### 7. Identify exception
- **Criteria.** Each difference becomes one numbered case of a named class (cost difference, in finance but not in the register, in the register but not in finance, and so on); an asset that agrees makes no case.
- **Walk it.** Open the run's cases; pick three and check each against the two source registers by hand.

### 8. Resolve exception
- **Criteria.** A resolution is *proposed* with a reason and *decided* by a second person; nothing changes on a proposal; only after approval does the register change, through its one writer.
- **Walk it.** Propose, then approve as someone else; open the asset and read its history.

### 9. Approve reconciliation
- **Criteria.** A run is approved only when every case is decided, by someone who did not start it; once approved it is frozen in the service and in the database; the audit trail is intact.
- **Walk it.** Decide the last case, sign off as the approver, try to change a case afterwards.

### 10. Generate report
- **Criteria.** A report from the catalogue shows the real rows of the person's own company; it can be printed and exported (the export is on the audit trail); a report the person may not run is not found.
- **Walk it.** Reports, open three reports, filter, print, export CSV and Excel, open the audit report as someone who may not.

### 11. Create incident
- **Criteria.** A call gets a reference; the service desk declares an incident for it with a severity; the call and the incident are linked both ways; the requester sees their own call and nobody else's.
- **Walk it.** Support, New call as a requester; declare the incident as the service desk.

### 12. Escalate incident
- **Criteria.** Escalation needs a reason; the call moves to the second line keeping its reference, its service-level clock, and its link to the incident; the escalation and its reason are on the trail.
- **Walk it.** Start the call, Escalate with a reason, check the second line sees it.

### 13. Resolve incident
- **Criteria.** The incident goes open, mitigated, resolved; it cannot be closed before its post-incident review is written, nor while linked calls are open; the requester confirms the call.
- **Walk it.** Work the incident through each status, write the review, close it.

### 14. Measure SLA
- **Criteria.** Targets are counted in business hours from the time the call is logged; a warning is raised once before a target and a breach recorded once after it; the quarter's figures count the real calls; availability is never invented when no heartbeat exists.
- **Walk it.** Log a call, leave it past its response target, read the support monitor and the quarter's figures; check Operations, Availability.

### 15. Create RFC
- **Criteria.** A change request names what changes, its risk and impact, its back-out and test plans and its window; it is numbered and lists its assets; it is a draft until submitted; an incomplete one cannot be submitted.
- **Walk it.** Changes, New change, submit; try submitting one with no back-out plan.

### 16. Perform UAT
- **Criteria.** A release cannot go into testing without tests; each run has a result and notes; only the latest run of a test counts; a failed required test blocks the release and says why.
- **Walk it.** Releases, add tests, move to UAT, run each, log a defect.

### 17. Approve deployment
- **Criteria.** The release manager and the tester cannot sign off the testing; an executive does; that executive cannot also approve deployment; a second executive approves; only then is it deployed; every step is on the trail.
- **Walk it.** Ready, sign off, approve, mark deployed, read the audit entries.

### 18. Audit activity
- **Criteria.** Who, what, when and where are recorded; an auditor reads and exports; a requester cannot; the chain verifies; no entry can be edited or deleted, not even by a direct database statement.
- **Walk it.** Audit, filter by a person, export, press Verify chain.

### 19. Generate quarterly SLA report
- **Criteria.** The review is made from the quarter's calls; it cannot be signed without a summary or by its author; a different executive signs; once signed it is final in the service and in the database.
- **Walk it.** Reviews, generate for the last quarter, write the summary, sign as a second executive.

### 20. Submit timesheet
- **Criteria.** A person keeps their own week; an empty sheet cannot be submitted; submitting locks it; a different person approves (never the owner); a rejection needs a reason and sends it back; an approved sheet is locked.
- **Walk it.** Timesheets, enter the week, submit; approve as a manager; try to edit.

## Sign-off

| Name | Role | Scenarios walked | Date | Signature |
| --- | --- | --- | --- | --- |
| | Acceptance owner | 1 to 20 | | |
| | Finance (scenarios 2, 6 to 9) | | | |
| | Service owner (scenarios 11 to 14, 19, 20) | | | |
| | Change owner (scenarios 15 to 17) | | | |
| | Auditor (scenarios 10, 18) | | | |

Acceptance means: every automated scenario green on the release commit, every scenario walked once on the host with the criteria met, and no open defect of severity 1 or 2 in the release's defect list (`Releases`, `Defects`).
