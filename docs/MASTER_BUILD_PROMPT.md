build a simple prototype using just html, css and js: MASTER BUILD PROMPT
Enterprise Asset Management, Verification, Reconciliation & Support System
1. PROJECT OBJECTIVE
Build a production-ready, enterprise-grade Asset Management, Asset Verification, Reconciliation and Support Management System that can replace or serve as an equivalent to Asset Infinity.
The system must not merely function as an asset register.
It must provide a complete operational platform for:

* Asset registration
* Asset lifecycle management
* Asset verification
* Physical asset scanning
* Barcode/RFID identification
* Asset movement tracking
* Asset reconciliation
* Financial register reconciliation
* General Ledger reconciliation
* Annual Financial Statement reconciliation
* Asset condition assessment
* Location verification
* Cost centre/responsibility verification
* Exception management
* Audit management
* Reporting
* User management
* Support and incident management
* SLA management
* System administration
* Security administration
* Capacity and storage management
* Preventative maintenance
* Change management
* UAT and release management
* Executive reporting
* Full audit trails

The system must be designed for a government/enterprise environment where data accuracy, accountability, traceability, security, auditability and operational continuity are mandatory.
The objective is to eliminate unnecessary manual intervention and spreadsheet-based processes wherever possible while still allowing controlled imports from existing financial and asset-management systems.
2. CORE DESIGN PRINCIPLE
The platform must operate as a single source of truth for physical asset verification and reconciliation, while maintaining controlled integration with external financial and asset systems.
The system should follow this principle:
IMPORT → VALIDATE → VERIFY → RECONCILE → EXCEPTION → APPROVE → AUDIT → REPORT → EXPORT
Every important operation must be traceable.
No critical data should be silently overwritten.
Every change to an asset must have:

* Who made the change
* What changed
* Previous value
* New value
* Date/time
* Source
* Reason
* Approval status where applicable

3. TECHNOLOGY REQUIREMENTS
Use a modern, maintainable enterprise technology stack.
Preferred stack:

* Laravel
* Livewire
* Tailwind CSS
* Alpine.js where appropriate
* PostgreSQL or MySQL
* REST APIs
* Queue workers
* Scheduled jobs
* WebSockets/realtime events where useful
* Role-based access control
* Policy-based authorization
* Comprehensive audit logging
* Automated testing
* CI/CD
* API documentation

The architecture must be modular so integrations, scanning devices, financial systems and future asset-management capabilities can be added without rewriting the core platform.
Do not create a prototype that is only visually complete.
Every feature represented in the UI must have working backend functionality.
Do not use fake data, dummy buttons, placeholder workflows or simulated functionality.
4. USER TYPES AND ACCESS CONTROL
Implement granular RBAC.
At minimum support:
System Administrator
Full platform administration.
Asset Manager
Asset register, verification, reconciliation, reports and approvals.
Finance Manager
Financial reconciliation, GL reconciliation, financial reports and approvals.
Auditor
Read-only audit access with access to complete audit trails.
Verification Officer
Physical asset verification and scanning.
Department/User Unit Manager
View and manage assets assigned to their department/unit.
Cost Centre Manager
View and approve assets assigned to their cost centre.
ICT Service Desk
First-line support and incident management.
Service Provider Consultant
Second-line support.
Service Provider Engineer
Third-line technical support.
Executive User
Executive dashboards, strategic reporting and escalated incidents.
Read-only User
Controlled reporting and viewing access.
Permissions must support:

* Organisation
* Department
* Business unit
* Cost centre
* Location
* Asset category
* Function
* Report
* Workflow
* Support ticket
* Approval

Users must never be able to access data outside their authorised scope.
5. ASSET REGISTER
Create a comprehensive asset register.
Each asset should support, at minimum:

* Unique asset ID
* Asset barcode
* Asset number
* RFID identifier
* Serial number
* Asset description
* Asset category
* Asset class
* Manufacturer
* Model
* Acquisition date
* Acquisition cost
* Current value
* Depreciation information
* Financial system reference
* GL account
* Cost centre
* Responsible person
* Responsible department
* Location
* Sub-location
* Asset status
* Asset condition
* Asset ownership
* Asset lifecycle status
* Warranty information
* Supplier
* Purchase order
* Invoice reference
* Current custodian
* Previous custodian
* Previous location
* Verification status
* Last verified date
* Next verification date
* Verification history
* Notes
* Attachments
* Photographs
* QR/barcode data
* RFID data

Support configurable custom fields.
6. ASSET LIFECYCLE
Implement the full lifecycle:

```
PLANNED
↓
PROCURED
↓
RECEIVED
↓
REGISTERED
↓
TAGGED
↓
ASSIGNED
↓
IN SERVICE
↓
TRANSFERRED
↓
UNDER MAINTENANCE
↓
RETIRED
↓
DISPOSED
```

Every lifecycle transition must be recorded.
Require appropriate approvals for sensitive transitions such as:

* Asset creation
* Asset transfer
* Asset disposal
* Asset write-off
* Asset reassignment
* Financial value changes

7. ASSET VERIFICATION
Create a complete physical asset verification module.
Users must be able to conduct verification using:
Manual Verification
Search and verify assets manually.
Barcode Scanning
Support:

* Barcode
* QR code

RFID
Support RFID-compatible readers such as UHF RFID devices.
The architecture must allow different scanner manufacturers/devices to be integrated through an abstraction layer.
Do not hard-code the system around one scanner manufacturer.
8. MOBILE / FIELD VERIFICATION
Create a responsive field-verification experience.
Verification users should be able to:

1. Select verification project
2. Select department
3. Select location
4. Scan asset
5. Automatically identify asset
6. Display asset information
7. Confirm physical presence
8. Confirm location
9. Confirm condition
10. Confirm responsible person
11. Capture photographs
12. Add notes
13. Record discrepancies
14. Submit verification

The system must support poor connectivity where practical.
Implement an offline-first verification architecture if technically feasible:

```
DEVICE
↓
LOCAL VERIFICATION QUEUE
↓
SYNC ENGINE
↓
SERVER
↓
VALIDATION
↓
RECONCILIATION
```

Handle:

* Duplicate scans
* Offline scans
* Sync conflicts
* Unknown assets
* Missing assets
* Duplicate assets
* Incorrect locations
* Incorrect custodians
* Damaged assets

9. VERIFICATION PROJECTS
Allow administrators to create verification campaigns.
Example:
2026 Annual Asset Verification
Configure:

* Start date
* End date
* Departments
* Locations
* Cost centres
* Asset categories
* Assigned verification team
* Verification rules
* Approval workflow

Track project progress.
Dashboard should show:

* Total assets
* Verified
* Not verified
* Missing
* Newly discovered
* Location mismatch
* Custodian mismatch
* Condition mismatch
* Duplicate
* Unknown
* Pending reconciliation
* Reconciled
* Approved

10. RECONCILIATION ENGINE
This is one of the most important parts of the platform.
Build a configurable reconciliation engine.
It must compare:
Physical Register
against
Financial Asset Register
and where required:
General Ledger
and:
Previous Annual Financial Statements
and:
Current-Year Additions
Support imports through:

* Excel
* CSV
* API
* Database integration
* Scheduled imports

Never blindly import data.
All imported data must pass through:

```
IMPORT
↓
VALIDATION
↓
NORMALISATION
↓
DUPLICATE DETECTION
↓
MATCHING
↓
RECONCILIATION
↓
EXCEPTION MANAGEMENT
↓
APPROVAL
```

11. RECONCILIATION MATCHING
Implement configurable matching rules.
Primary matching:

* Asset number
* Barcode
* Serial number
* RFID

Secondary matching:

* Description
* Manufacturer
* Model
* Location
* Cost centre
* Acquisition date
* Financial value

Provide match confidence:

```
EXACT MATCH
HIGH CONFIDENCE
POSSIBLE MATCH
MISMATCH
NO MATCH
```

Allow administrators to configure matching rules.
12. RECONCILIATION EXCEPTIONS
Automatically identify:

* Asset physically found but absent from financial register
* Financial asset but physically missing
* Duplicate asset numbers
* Duplicate serial numbers
* Incorrect barcode
* Incorrect location
* Incorrect cost centre
* Incorrect custodian
* Incorrect description
* Incorrect asset condition
* Incorrect financial value
* Unregistered asset
* Retired asset still physically present
* Physically missing asset still financially active
* New acquisition missing from asset register
* Financial register asset missing physical verification
* Physical asset with no financial record

Each exception must become a trackable case.
Example:

```
Exception #EX-000123

Asset: AST-001928
Issue: Physical asset found but not in financial register

Status:
OPEN

Assigned To:
Finance Manager

Action:
Investigate

Resolution:
Pending

Audit Trail:
Complete
```

13. NEW ASSET RECONCILIATION
Create a dedicated current-year additions module.
Reconcile newly acquired assets against:

* Purchase records
* General Ledger
* Current asset register
* Previous asset register
* Annual Financial Statements

Show:

```
CURRENT YEAR ADDITIONS
----------------------

GL Additions
Asset Register Additions
Physically Verified Additions
Unverified Additions
Missing Financial Records
Duplicate Additions
Value Differences
```

14. REPORTING ENGINE
Create a powerful report builder.
Users must be able to:

* Filter
* Group
* Sort
* Save views
* Create custom reports
* Export Excel
* Export CSV
* Export PDF
* Schedule reports
* Email reports
* Share reports according to permissions

Reports should include:
Asset Register Report
Asset Verification Report
Missing Assets Report
Newly Found Assets Report
Location Exception Report
Cost Centre Report
Asset Condition Report
Asset Movement Report
Reconciliation Report
GL Reconciliation Report
Current-Year Additions Report
AFS Reconciliation Report
Audit Report
Exception Report
SLA Report
Incident Report
Support Utilisation Report
Executive Report
15. DASHBOARDS
Create separate dashboards.
Executive Dashboard
Display:

* Total assets
* Total asset value
* Verification percentage
* Reconciliation percentage
* Outstanding exceptions
* Missing assets
* New assets
* Critical issues
* SLA performance
* System availability
* Open incidents

Use clear executive-level visualisations.
Asset Manager Dashboard
Display:

* Verification progress
* Reconciliation progress
* Exceptions
* Missing assets
* Unverified assets
* Location discrepancies
* Condition issues
* Current-year additions

Finance Dashboard
Display:

* Asset register value
* GL reconciliation
* AFS reconciliation
* Additions
* Disposals
* Variances
* Unreconciled assets

Verification Dashboard
Display:

* Assigned verification projects
* Assets to verify
* Verified
* Remaining
* Exceptions
* Daily progress

16. ASSET MOVEMENT MANAGEMENT
Implement controlled asset movement.
Users must be able to request:

```
MOVE ASSET
```

Workflow:

```
REQUEST
↓
VALIDATE
↓
APPROVAL
↓
MOVE
↓
SCAN
↓
CONFIRM NEW LOCATION
↓
UPDATE REGISTER
↓
AUDIT LOG
```

Capture:

* Previous location
* New location
* Previous custodian
* New custodian
* Reason
* Requested by
* Approved by
* Date
* Supporting documentation

17. CONDITION MANAGEMENT
Create standard condition categories:

* New
* Excellent
* Good
* Fair
* Poor
* Damaged
* Beyond economical repair
* Obsolete
* Missing
* Disposed

Allow configurable condition values.
Capture condition history.
18. SUPPORT AND SERVICE MANAGEMENT
Build an integrated IT/service management module.
Users must be able to create:
Incidents
Service Requests
Problems
Change Requests
Maintenance Requests
Each ticket must include:

* Reference number
* Requester
* Department
* Priority
* Severity
* Category
* Description
* Attachments
* Assigned team
* Assigned engineer
* SLA
* Response time
* Resolution target
* Status
* Resolution
* Root cause
* Audit history

19. SUPPORT WORKFLOW
Implement:

```
USER
↓
ICT SERVICE DESK
↓
FIRST LINE SUPPORT
↓
DIAGNOSIS
↓
RESOLUTION
↓
OR
↓
ESCALATION
↓
SECOND LINE
↓
THIRD LINE
↓
RESOLUTION
↓
USER CONFIRMATION
↓
CLOSURE
```

Maintain the original call reference number throughout escalation.
20. SLA ENGINE
Build a configurable SLA engine.
Support:
Standard Service
Availability:
24/7 except approved maintenance.
Support hours:
08:30–16:30 Monday–Friday excluding holidays.
Response target:
1–4 hours.
Resolution target:
2–12 hours.
SLA achievement target:
90%.
Executive Service
Availability:
24/7 except approved maintenance.
Response target:
1–2 hours.
Resolution target:
2–4 hours.
SLA achievement target:
98%.
SLA thresholds must be configurable rather than hard-coded.
21. SLA MONITORING
Automatically calculate:

* Response time
* Resolution time
* SLA compliance
* SLA breach
* Time remaining
* Time overdue
* Escalation status

Provide visual indicators:

```
GREEN = Within SLA
AMBER = Approaching SLA
RED = SLA Breached
```

Trigger notifications before breaches.
22. INCIDENT MANAGEMENT
Implement incident lifecycle:

```
OPEN
↓
ASSIGNED
↓
IN PROGRESS
↓
PENDING INFORMATION
↓
ESCALATED
↓
RESOLVED
↓
USER VALIDATION
↓
CLOSED
```

Maintain complete incident history.
23. PROBLEM MANAGEMENT
Allow multiple incidents to be linked to one problem.
Capture:

* Problem statement
* Root cause
* Related incidents
* Impact
* Workaround
* Permanent fix
* Known error
* Resolution
* Preventative action

24. CHANGE MANAGEMENT
Implement Request for Change.
Every production change must support:

* RFC number
* Requester
* Description
* Business justification
* Risk
* Impact
* Implementation plan
* Rollback plan
* Testing
* UAT
* Approval
* Scheduled deployment
* Deployment result
* Post-implementation review

25. UAT AND RELEASE MANAGEMENT
No major system change may move directly into production.
Required workflow:

```
DEVELOPMENT
↓
TEST
↓
UAT
↓
USER SIGN-OFF
↓
APPROVAL
↓
PRODUCTION
```

Record:

* Test cases
* Expected results
* Actual results
* Pass/fail
* Tester
* Date
* Approval
* Evidence

26. SYSTEM ADMINISTRATION
Implement administration capabilities for:

* Users
* Roles
* Permissions
* Departments
* Locations
* Cost centres
* Asset categories
* Conditions
* Statuses
* SLA rules
* Workflows
* Notifications
* Integrations
* Import templates
* Report templates
* System configuration

27. SECURITY ADMINISTRATION
Implement enterprise security.
Required:

* Strong authentication
* Role-based permissions
* Policy-based authorization
* Password policies
* Session management
* MFA-ready architecture
* Login history
* Failed login monitoring
* API authentication
* Encryption
* Secure file uploads
* Audit logging
* IP/device logging where appropriate
* Data access logging
* Security event logging

Sensitive operations should require elevated permissions.
28. AUDIT TRAIL
Create an immutable audit trail.
Log:

* Login
* Logout
* Asset creation
* Asset update
* Asset deletion
* Asset movement
* Asset verification
* Reconciliation
* Import
* Export
* Approval
* Rejection
* Incident changes
* SLA changes
* User changes
* Permission changes
* Configuration changes
* API activity
* Administrative activity

The audit log must clearly answer:
WHO did WHAT, WHEN, WHERE, FROM WHAT VALUE, TO WHAT VALUE, and WHY?
29. DATA IMPORT ENGINE
Build a robust Excel/CSV import system.
Users must be able to upload existing registers.
Before committing data:

```
UPLOAD
↓
READ
↓
MAP COLUMNS
↓
VALIDATE
↓
SHOW ERRORS
↓
PREVIEW
↓
APPROVE
↓
IMPORT
```

Never partially corrupt the database if an import fails.
Use transactions where appropriate.
Show:

* Total records
* Valid records
* Invalid records
* Duplicates
* Warnings
* Errors

Allow error export.
30. INTEGRATION ARCHITECTURE
Design the system around an integration layer.
Support:

* REST APIs
* Webhooks
* CSV
* Excel
* SFTP
* Database connections where approved

Potential integrations:

* Financial systems
* ERP systems
* General Ledger
* Existing Asset Management Systems
* Identity providers
* Email
* SMS
* RFID readers
* Barcode scanners
* Mobile devices

The system must not assume that Asset Infinity is the only external platform.
Use an adapter/interface architecture.
31. API PLATFORM
Create a documented API.
API must support:

* Assets
* Verification
* Locations
* Users
* Departments
* Cost centres
* Movements
* Reconciliation
* Exceptions
* Incidents
* Reports
* Notifications

Use:

* Authentication
* Authorization
* Rate limiting
* Validation
* Versioning
* Logging

32. NOTIFICATION ENGINE
Support:

* Email
* In-app notifications
* Optional SMS
* Webhooks

Notify users about:

* Asset assignments
* Verification assignments
* Verification failures
* Exceptions
* Missing assets
* Approval requests
* SLA approaching breach
* SLA breach
* Incident escalation
* Change approval
* Reconciliation completion
* Report availability

Notifications must be configurable.
33. MAINTENANCE MANAGEMENT
Implement operational maintenance features:
Preventative Maintenance
Schedule:

* Database maintenance
* Application maintenance
* Security updates
* Backups
* Integration checks
* Device maintenance

Record:

* Planned maintenance
* Actual maintenance
* Engineer
* Start/end time
* Impact
* Result

34. SYSTEM AVAILABILITY
Build monitoring for:

* Application availability
* API availability
* Database availability
* Integration availability
* Scanner connectivity
* Queue health
* Scheduled jobs
* Storage capacity

Create a system health dashboard.
35. STORAGE MANAGEMENT
Monitor:

* Database size
* File storage
* Attachments
* Photos
* Backups
* Log storage

Configure retention policies.
36. CAPACITY MANAGEMENT
Monitor:

* Users
* Assets
* Transactions
* Verification records
* Attachments
* API traffic
* Queue volume
* Database growth

Provide capacity warnings before limits are reached.
37. SLA CONTRACT MANAGEMENT
Create a contract/SLA module.
Capture:

* Service provider
* Contract start date
* Contract end date
* Licence terms
* Unlimited-user licence
* Monthly support hours
* Quarterly meeting hours
* SLA targets
* Response targets
* Resolution targets
* Escalation rules
* Renewal date

Current contractual model:
Annual Licence
Unlimited users.
Monthly Support
80 hours/month.
Quarterly SLA Meeting
8 hours per quarter.
Track utilisation automatically.
Example:

```
MONTHLY SUPPORT

Allocated: 80h
Used: 54h
Remaining: 26h
```

38. TIMESHEETS
Service providers must submit timesheets.
Capture:

* Consultant
* Date
* Start time
* End time
* Hours
* Activity
* Ticket/RFC
* Description
* Approval status

Automatically calculate:

* Monthly hours used
* Quarterly hours used
* SLA allocation
* Remaining hours
* Over-utilisation

39. QUARTERLY SLA REVIEW
Create a quarterly review workflow.
Automatically generate:

* SLA performance
* Incidents
* Response times
* Resolution times
* SLA breaches
* Support hours
* System availability
* Outstanding issues
* Changes
* Problems
* Risks
* Recommendations

Generate meeting minutes.
Workflow:

```
QUARTER CLOSE
↓
GENERATE SLA REPORT
↓
REVIEW
↓
MEETING
↓
MINUTES
↓
APPROVAL
↓
ACTION ITEMS
↓
TRACK TO COMPLETION
```

40. EXECUTIVE GOVERNANCE
Create a governance dashboard for executive users.
It must answer within seconds:
How many assets do we have?
What are they worth?
How many have been physically verified?
How many are missing?
How many financial discrepancies exist?
What are the biggest risks?
Are we meeting our SLA?
Is the system available?
What requires executive attention?
What actions are overdue?
41. SEARCH
Build global search.
Users should be able to search:

* Asset number
* Barcode
* Serial number
* RFID
* Description
* Location
* Cost centre
* Responsible person
* Ticket number
* Exception number
* Verification project

Search must be fast and permission-aware.
42. DOCUMENT MANAGEMENT
Allow attachments against:

* Assets
* Verification records
* Reconciliation cases
* Incidents
* Problems
* RFCs
* SLA meetings
* Contracts

Support:

* PDF
* Excel
* Word
* Images

Maintain document metadata and audit history.
43. DATA QUALITY ENGINE
Create automated data-quality checks.
Detect:

* Missing mandatory fields
* Duplicate assets
* Duplicate serial numbers
* Invalid asset numbers
* Invalid cost centres
* Invalid locations
* Orphan records
* Stale records
* Conflicting values
* Financial discrepancies

Provide a data-quality score.
Example:

```
ASSET REGISTER QUALITY
92%

Completeness      97%
Uniqueness        95%
Financial Match   91%
Location Accuracy 89%
Verification      94%
```

44. AUTOMATION ENGINE
The platform should automate repetitive administrative work.
Examples:
Daily

* Check integrations
* Check failed imports
* Check overdue incidents
* Check SLA breaches
* Check verification progress

Weekly

* Generate exception reports
* Send management summaries
* Identify stale assets

Monthly

* Generate support utilisation
* Generate SLA report
* Reconciliation summaries

Quarterly

* Generate SLA review pack
* Generate meeting minutes
* Generate governance report

45. USER EXPERIENCE
The system must look and feel like a modern enterprise SaaS platform.
Do NOT create an outdated government-style interface.
Design principles:

* Clean
* Professional
* Fast
* Intuitive
* Accessible
* Responsive
* Minimal cognitive load
* Strong information hierarchy
* Excellent tables
* Powerful filtering
* Clear status indicators
* Consistent actions
* Mobile-friendly verification

Avoid:

* Excessive cards
* Decorative dashboards
* Generic AI-generated layouts
* Unnecessary gradients
* Excessive animations
* Huge empty spaces
* Fake charts
* Placeholder data

The UI must prioritise operational usefulness.
46. DATA VISUALISATION
Charts must be based on real database data.
Support:

* Verification progress
* Reconciliation status
* Asset distribution
* Asset value
* Exceptions
* SLA compliance
* Incidents
* System availability
* Asset condition
* Asset movements

No hardcoded chart values.
47. PERFORMANCE REQUIREMENTS
The platform must be designed for enterprise-scale usage.
Optimise:

* Database queries
* Indexes
* Pagination
* Queues
* Background processing
* Caching
* API calls
* Large imports
* Large exports
* Search
* Reporting

Do not load thousands of records into browser memory unnecessarily.
48. RELIABILITY
Implement:

* Automated backups
* Backup verification
* Disaster recovery strategy
* Error monitoring
* Queue retry mechanisms
* Failed-job handling
* Integration retry mechanisms
* Transaction safety
* Health checks
* Monitoring

No critical operation should fail silently.
49. DISASTER RECOVERY
Define and implement:
RPO
Maximum acceptable data loss.
RTO
Maximum acceptable recovery time.
Include:

* Database backups
* File backups
* Configuration backups
* Encryption keys
* Recovery procedures
* Backup testing
* Disaster recovery documentation

50. TESTING
Create automated tests for:
Unit tests
Business logic.
Feature tests
Complete workflows.
Integration tests
External systems.
API tests
Endpoints.
Permission tests
Role isolation.
Import tests
Excel/CSV processing.
Reconciliation tests
Matching engine.
SLA tests
Response/resolution calculations.
Security tests
Authorization and access control.
Browser tests
Critical user journeys.
51. ACCEPTANCE TESTING
Create a formal UAT framework.
Critical workflows must have acceptance criteria.
At minimum test:

1. Create asset
2. Import asset register
3. Scan asset
4. Verify asset
5. Move asset
6. Reconcile asset
7. Identify exception
8. Resolve exception
9. Approve reconciliation
10. Generate report
11. Create incident
12. Escalate incident
13. Resolve incident
14. Measure SLA
15. Create RFC
16. Perform UAT
17. Approve deployment
18. Audit activity
19. Generate quarterly SLA report
20. Submit timesheet

52. NO FAKE FUNCTIONALITY
This is mandatory.
Do not implement:

* Fake dashboards
* Dummy reports
* Fake API responses
* Placeholder charts
* Buttons that do nothing
* "Coming soon" features
* Simulated scanning
* Hardcoded statistics
* Fake integrations
* Fake SLA calculations

If a feature cannot currently be integrated, build the correct integration architecture and clearly identify the required external configuration.
53. DEVELOPMENT APPROACH
Build the system incrementally.
Phase 1 — Foundation

* Authentication
* RBAC
* Organisation structure
* Database
* Audit system
* Asset register

Phase 2 — Verification

* Verification projects
* Mobile verification
* Barcode
* QR
* RFID architecture
* Verification workflows

Phase 3 — Reconciliation

* Import engine
* Matching engine
* Exceptions
* GL reconciliation
* AFS reconciliation
* Current-year additions

Phase 4 — Reporting

* Report builder
* Exports
* Dashboards
* Executive reporting

Phase 5 — Service Management

* Service desk
* Incidents
* Problems
* RFC
* SLA engine
* Escalations
* Timesheets

Phase 6 — Integrations

* Financial systems
* APIs
* Identity
* Notifications
* Scanner devices

Phase 7 — Enterprise Hardening

* Security
* Performance
* Disaster recovery
* Monitoring
* Automated testing
* CI/CD

54. IMPLEMENTATION RULES FOR THE DEVELOPMENT AGENT
Before writing code:

1. Inspect the existing repository.
2. Understand the existing architecture.
3. Identify reusable components.
4. Identify existing database structures.
5. Identify existing authentication.
6. Identify existing integrations.
7. Identify technical debt.
8. Produce an implementation plan.
9. Identify dependencies.
10. Identify risks.

Do not blindly rewrite an existing application.
If an existing feature works, improve it rather than replacing it unnecessarily.
55. PAGE-BY-PAGE IMPLEMENTATION
Create and fully implement at least:

```
/dashboard

/assets
/assets/create
/assets/{asset}
/assets/{asset}/edit

/verification
/verification/create
/verification/{project}

/reconciliation
/reconciliation/import
/reconciliation/{case}

/exceptions
/exceptions/{exception}

/movements

/reports
/reports/builder

/incidents
/incidents/{incident}

/problems
/problems/{problem}

/changes
/changes/{change}

/sla
/sla/dashboard

/timesheets

/contracts

/users
/roles
/permissions

/locations
/departments
/cost-centres

/integrations

/system-health

/audit-log

/settings
```

Every page must be fully functional.
56. REAL DATA REQUIREMENT
The system must operate against real persisted database data.
For every dashboard:

```
DATABASE
↓
QUERY
↓
BUSINESS LOGIC
↓
UI
```

Never:

```
HARDCODED DATA
↓
UI
```

57. AUDITABILITY REQUIREMENT
At any point an auditor must be able to trace:

```
SOURCE DATA
↓
IMPORT
↓
VALIDATION
↓
VERIFICATION
↓
RECONCILIATION
↓
EXCEPTION
↓
ACTION
↓
APPROVAL
↓
FINAL RESULT
```

The system must preserve this history permanently according to configured retention policies.
58. SECURITY REQUIREMENT
Treat the system as an enterprise/government-grade application.
Assume that:

* Users may attempt unauthorised access.
* Imports may contain malicious or incorrect data.
* APIs may be abused.
* Files may be malicious.
* Users may accidentally modify important records.
* Integrations may fail.
* External systems may return incorrect data.

Implement appropriate defensive controls.
59. DEPLOYMENT
Prepare the application for production deployment.
Provide:

* Environment configuration
* Database migrations
* Seed/configuration scripts where appropriate
* Queue configuration
* Scheduler configuration
* Storage configuration
* Cache configuration
* Web server configuration
* SSL requirements
* Backup configuration
* Monitoring
* Logging
* CI/CD
* Rollback procedure

60. DOCUMENTATION
Produce complete documentation.
At minimum:
Technical Documentation

* Architecture
* Database
* APIs
* Integrations
* Security
* Deployment

User Documentation

* Asset management
* Verification
* Reconciliation
* Reports
* Incidents
* SLA
* Administration

Operational Documentation

* Backup
* Disaster recovery
* Maintenance
* Monitoring
* Incident response

UAT Documentation

* Test cases
* Acceptance criteria
* Sign-off

61. SUCCESS CRITERIA
The project is successful only when the platform can replace the core operational functions currently performed through spreadsheets and disconnected processes.
A user should be able to:

1. Import an existing asset register.
2. Validate the data.
3. Create a verification campaign.
4. Scan physical assets.
5. Verify assets.
6. Capture discrepancies.
7. Reconcile against financial records.
8. Identify exceptions.
9. Assign exceptions.
10. Resolve exceptions.
11. Approve reconciliations.
12. Generate management reports.
13. Track asset movements.
14. Manage support incidents.
15. Track SLA performance.
16. Manage changes.
17. Maintain a complete audit trail.
18. Produce quarterly governance reports.

62. FINAL DEVELOPMENT DIRECTIVE
Do not treat this document as a simple requirements checklist.
Treat it as the product specification and architecture baseline for a complete enterprise Asset Intelligence platform.
Where requirements are ambiguous:

1. Identify the ambiguity.
2. Determine the safest enterprise-grade interpretation.
3. Document the assumption.
4. Implement the configurable solution where possible.

Where requirements overlap, consolidate them into a coherent workflow rather than creating duplicate features.
Where manual processes exist, identify opportunities for automation.
Where Excel is currently used, provide controlled import/export functionality while progressively moving the process into the platform.
Where an external system is involved, use an integration adapter rather than coupling the core application directly to that system.
Where an action can affect financial, compliance or audit data, require appropriate validation, permissions and audit trails.
The final system must be:
Secure.
Auditable.
Scalable.
Reliable.
Configurable.
Integration-ready.
Mobile-friendly.
Real-time where appropriate.
Enterprise-grade.
Production-ready.
The goal is not to build another asset register.
The goal is to build a complete Asset Intelligence and Governance Platform that gives management a trusted, real-time view of what assets exist, where they are, who is responsible for them, what they are worth, whether they have been physically verified, whether they reconcile financially, what exceptions exist, and what action is required.