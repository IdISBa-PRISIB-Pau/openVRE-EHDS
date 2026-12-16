# Open Virtual Research Environment - EHDS
This is an attempt to implement EHDS roles and workflows to the openVRE-core-dev made with help of Claude Sonnet 5.5 with demostration purpouses only.


## EHDS adaptation

Implements, for demonstration purposes, the roles and workflows of the European Health Data Space (Regulation (EU) 2025/327) on top of openVRE-core-dev.

### Roles (Keycloak realm roles, `roles` claim)

| Role | Can |
|---|---|
| `ehds-data-holder` | Upload datasets into HDAB-controlled staging |
| `ehds-hdab` | Approve/reject datasets, decide permit applications, authorise results release, revoke permits |
| `ehds-data-user` | Apply for access, work on approved data in a project, request release of results |

### Workflow

1. **Data upload and classification (holder).** Files go to a staging area (Art. 60, 73(2)). The holder classifies every column of tabular files (CSV/TSV) as direct identifier, quasi-identifier, special-category, other personal or non-personal data, with an optional note. The HDAB reviews the dataset and its variables and decides: approve as is (stating how the data was prepared), **treat the data itself**, return it to the holder with required treatments, or reject it. Researchers cannot see a dataset until the HDAB approves it.
   - **HDAB treatment (Art. 57(1)(b), Art. 66).** Per column the HDAB picks: remove, pseudonymise (keyed HMAC with a per-dataset key derived from an HDAB master key that stays on the server), generalise numbers into bands, generalise dates to year or month, truncate text, or group rare values. Direct identifiers must be removed or pseudonymised. A preview shows k-anonymity over the quasi-identifiers (smallest group size) before and after, without changing anything. Applying it publishes a treated copy; the original stays in a private folder and is never served; treatments and the input and output hashes go to the audit log. Researchers see a summary of the classification and the preparation.
2. **Access application (researcher).** The researcher selects project and datasets, states the purpose and **attaches the research protocol and the ethics committee approval** (the research protocol is required; the ethics approval is required unless the applicant states, with a reason, that national law does not require an ethics assessment, Art. 67(2)(j); PDF, DOC, DOCX, ODT or TXT, max 20 MB). Documents are stored outside user data; their sha256 is recorded on the permit and in the audit log.
3. **Data permit (HDAB).** The HDAB reviews the application and downloads the supporting documents (each download is audited), then issues a permit with validity (max 10 years, Art. 68), allowed tools and conditions, or refuses it with a justification. Approved datasets appear in the project as read-only hard links under `ehds/`.
4. **Processing.** Only tools listed in the permit can run, inside the secure environment. Egress paths (download, view, move, launch) are gated.
5. **Release of results (HDAB).** The researcher requests release of specific result files. The HDAB inspects them and authorises or refuses. The authorisation is bound to the file's size and modification time, so a file changed afterwards needs a new request. Only authorised files can be downloaded (Art. 73(2)).
6. **Audit.** Identifiable log of all EHDS actions, kept at least 1 year (Art. 73(1)(e)).

### Main files

- `front_end/openVRE/public/phplib/ehds.inc.php`: core library (datasets, permits, releases, gates, audit).
- `front_end/openVRE/public/ehds/{holder,hdab,researcher}.php`: role pages.
- `front_end/openVRE/public/applib/ehdsAction.php`: POST endpoint (CSRF-protected) plus audited GET downloads (`review_file`, `permit_doc`).
- `mongodb/init_documents/ehds_*.json`, `role_permissions.json`, `mongodb/migrations/ehds-roles.js`, `keycloak/realms/realm-sample.json`.
- `scripts/ehds_expire.php`: expires permits and releases (schedule it, e.g. daily).
- `ehds_logic_test.php`: logic test of the core rules.

### Running it (Windows, Docker Desktop, Git Bash)

Run from a normal Windows folder (not WSL), with Docker Desktop running and your user in the `docker-users` group.

1. **Line endings.** Shell scripts must be LF or `bao-server` will not start:
   ```bash
   git config core.autocrlf false
   find . -name '*.sh' -not -path './.git/*' -exec sed -i 's/\r$//' {} +
   ```
2. **`.env`** from `.env.sample`. Set `KEYCLOAK_SERVER=http://host.docker.internal:9099` (resolvable from both the browser and the containers; otherwise Apache's `mod_auth_openidc` cannot reach Keycloak and login returns a 500).
3. **Config.** `cp front_end/openVRE/config/globals.inc.php.sample front_end/openVRE/config/globals.inc.php`. An older copy that lacks `$GLOBALS['userDataDir']` causes "Cannot access VRE data".
4. **Start:** `docker compose --profile local_auth up -d --build`
5. **Existing Mongo volume.** `init_documents` only load when the volume is first created. If it predates the EHDS changes, run the migration:
   ```bash
   MSYS_NO_PATHCONV=1 docker exec -i my-mongodb mongosh -u user -p user --authenticationDatabase openVRE openVRE --quiet < mongodb/migrations/ehds-roles.js
   ```
6. **Keycloak** (`http://host.docker.internal:9099`, realm `project`, client `open-vre`): create three users with passwords and assign the realm roles `ehds-data-user`, `ehds-data-holder`, `ehds-hdab`. Recreating the containers wipes Keycloak users.
7. Log in at `http://openvre.localhost:8088` (accept the terms of use on first login).

Prefix `docker exec` commands with `MSYS_NO_PATHCONV=1` in Git Bash, otherwise paths starting with `/` get rewritten.

### Troubleshooting

| Symptom | Cause / fix |
|---|---|
| `bao-server` does not start | CRLF in `openbao-dev-entrypoint.sh`; see step 1 |
| Internal Server Error on login | Keycloak not reachable from Apache; see step 2 |
| "Cannot access VRE data" | `userDataDir` missing in `globals.inc.php`; see step 3 |
| No EHDS menu / roles missing | Mongo volume predates the patch; see step 5 |
| Huge logo or unstyled EHDS pages | Page name missing from the layout whitelist in `htmlib/header.inc.php` (`holder`, `hdab`, `researcher` must be listed) |

### Deploying on another machine (for example a Linux server)

Everything in the stack is portable except a few values in `.env` that describe the machine. Checklist:

1. **Clone** the repository (`.gitattributes` keeps shell scripts LF on any OS), copy `.env.sample` to `.env` and `globals.inc.php.sample` to `globals.inc.php`.
2. **`FRONTEND_HOST_PATH`**: the repository path as the Docker engine sees it (see the comments in `.env.sample`). Linux: the real absolute path, e.g. `/opt/openVRE-EHDS`. Docker Desktop on Windows: `/run/desktop/mnt/host/<drive>/<path>`. Check it before launching any tool:
   ```bash
   docker run --rm -v "$FRONTEND_HOST_PATH/shared_data":/x alpine ls /x
   ```
   It must list `userdata` and the other shared folders; an empty or failing listing means the path is wrong, and tool containers would see empty folders.
3. **`UID`, `GID`, `DOCKER_GROUP`**: the user that owns `shared_data` (1000 by default) and the numeric id of the `docker` group (`getent group docker | cut -d: -f3` on Linux).
4. **`SERVER_DOMAIN` and `KEYCLOAK_SERVER`**: use the real host name or IP of the machine. `KEYCLOAK_SERVER` must be reachable by both the browser and the containers. `host.docker.internal` is only for a single-machine Docker Desktop demo.
5. **Start:** `docker compose up -d --build` (`COMPOSE_PROFILES=local_auth` in `.env` includes the local Keycloak).
6. **Build the tool images:** `bash scripts/build_tools.sh`. Tool images are not pulled from a registry.
7. **Accounts:** a fresh Keycloak volume imports three demo users (`holder@ehds.test`, `hdab@ehds.test`, `researcher@ehds.test`, password `ehds-demo`). Change or remove them anywhere outside a demo.
8. **Existing Mongo volume** from an older version: run `mongodb/migrations/ehds-roles.js` (see above). A fresh volume needs nothing.
9. **One filesystem:** `shared_data` must be a single local filesystem (datasets are linked into projects with hard links). A network share may refuse them.
10. **Smoke check:** `docker ps` shows five containers, you can log in as each role, `docker images` lists `mock_tool:latest`, and a `mock_tool` run produces a `run000` folder with `.results.json`.

### Status

The full flow has been tested end to end on Docker Desktop (Windows): holder upload, HDAB dataset approval, researcher application with documents, permit, linking datasets into the project, running `mock_tool`, refused download, release request, HDAB authorisation and download. Open: scheduling `scripts/ehds_expire.php`, a negative test that a modified file needs a new release, and the items under To do.

### Conformity with the reference specifications

References: TEHDAS2 [D7.4, technical specification for secure processing environments](https://zenodo.org/records/20266473) (Feb 2026) and its [guideline on using data in an SPE](https://tehdas.eu/wp-content/uploads/2025/10/guideline-on-how-to-use-data-in-a-secure-processing-environment.pdf); EOSC Health Data Task Force [Deliverable 1](https://zenodo.org/records/19254262) (Mar 2026, a landscape and gap analysis that sets no requirements). Other references read for ideas (not requirements): [Azure TRE](https://github.com/microsoft/AzureTRE) (Microsoft/CGI open-source trusted research environment on Azure, with an airlock for imports and exports; not EHDS-specific) and [MinimumViableHealthDataspacev2](https://github.com/ma3u/MinimumViableHealthDataspacev2) (EHDS demo on synthetic data using the Eclipse data space stack and HealthDCAT-AP). EOSC-ENTRUST [TRE Requirements Repository](https://inab.github.io/ENTRUST_TRE_Requirements_Repository/docs) (69 baselined requirements for trusted research environments, IDs `R001` to `R076`; not EHDS-specific; read from a copy of the repository) and the EOSC-ENTRUST [blueprint D13.4 v1](https://health-ri.github.io/AIDA/resources/EOSC-ENTRUST_D13.4-blueprint-v1.pdf) (draft). These are **non-binding** preparatory work. The binding text is Art. 73 EHDS; the implementing act on secure processing environments is due 27 March 2027, so this table is a snapshot against the drafts, not a certification. IDs are D7.4 requirement IDs. Reviewed once from summaries of the documents (D7.4 annexes not read): recheck against the source before relying on it.

| Requirement | Status | Where we stand |
|---|---|---|
| EHDSR-1, 3, 10: access by data permit, named users, datasets identified in the permit | Met | Permit lists datasets and named people (PI + investigators) |
| EHDSR-11: data holder uploads the permitted data | Met | Holder page |
| EHDSR-12, 13, TIR-25: only non-personal results leave; HDAB confirms; file transfer restricted | Met | Egress gates and HDAB release step |
| EHDSR-7, OPR-17: logs identify the actor; imports, releases and admin actions recorded | Met | `ehds_audit` (person, project, role) |
| OPR-1: logical separation of concurrent permits | Met (first version) | One owner account per permit; not yet tested live with two accounts |
| OPR-21: halt access promptly | Met | Revoking a permit ejects members on their next request |
| Pseudonymised inside, anonymous outside (guideline) | Met | HDAB treatments and release review |
| Team changes need an approved permit amendment (guideline) | Open | Team is fixed at approval; amendment flow is on the to-do list |
| Linking with other data must be declared and authorised in the permit (guideline); ENTRUST R049 (import requests must be part of the project application) | Partial | Imported files are free while unchanged. Needs a per-permit "researcher may import files" option, off by default, and a declaration in the application |
| SPER-7: no open connections from project environments | Open | Tool containers share the Docker network (see security hardening) |
| EHDSR-5, TIR-22, OPR-11: strong authentication (MFA) | Open | Keycloak is used; MFA is not enforced or documented |
| EHDSR-8, OPR-18: logs kept at least 1 year, integrity protected (5 years recommended) | Open | Plain Mongo documents; no tamper evidence, retention policy or export |
| OPR-6: end the SPE at permit expiry; delete data including backups within 6 months | Partial | `scripts/ehds_expire.php` exists but is not scheduled; backups not covered |
| SDR-3: protection at rest and in transit | Open | Demo runs over HTTP; no encryption at rest |
| TIR-24: lock idle sessions | Not checked | |
| TIR-5: file types and transfer direction configurable per workspace | Open | |
| TIR-18: interactive remote-desktop access | Different design | Tool-based processing instead |
| Metadata in HealthDCAT-AP (EOSC D1; the standard EHDS prescribes) | Open | Catalogue is not exported in that format |
| Organisational duties: ISMS (ISO 27001), DPIA, internal/external audits, training, incident notification (OPR-7 to 14, 19, 20, 24) | Operator | Outside the software; the audit export and reports below support them |


**EOSC-ENTRUST requirements (selected).** The ENTRUST repository is a general TRE catalogue, so only the requirements that apply to this software are listed. Priority numbers are not explained in the part I read, so they are not used here.

| Requirement | Status | Where we stand |
|---|---|---|
| R013, R071: output release following statistical disclosure control (SDC) with clear rules | Partial | The HDAB reviews every release by hand. No written SDC rules or automatic check (for example a minimum cell count in result tables) |
| R057, R062: governance checks at several stages without bottlenecks; automate the reviews | Partial | Checks at dataset approval, permit and release, not at job submission. The HDAB review is fully manual |
| R003, R063: de-identification guidelines; automated anonymisation | Met | HDAB treatments and k-anonymity |
| R049: import requests must be part of the project application | Partial | See the imported files row above |
| R023, R039: data quality checks and a quality label | Open | Data quality label to-do (Art. 78) |
| R024, R046, R050: two-factor authentication; diverse user groups; identity freshness | Open | Keycloak; not enforced or checked |
| R014, R047, R052: safe-researcher training recorded in the identity; access by attributes (affiliation, ethics approval) | Partial | Permit applications carry documents. No training or certification record before a permit |
| R031: data kept only for the agreed period | Partial | Expiry script not scheduled |
| R034: backup of analyses for the project's length | Open | |
| R009, R025: archive code and intermediate results for reproducibility; R010: persistent IDs for datasets | Open | |
| R001, R008: encryption in transit and at rest | Open | See above |
| R041: misuse alerts beyond logging | Open | |
| R053, R054, R065: logging, searchable audit views, GDPR-compliant audit retention and privacy of audit data | Partial | Audit exists. Search, retention and a privacy review of what the log stores (IP address, e-mail) are open |
| R006: access to open resources (reference data, ontologies) from inside the environment | Partial | Researchers can import non-personal files. No internet access from tools |
| R004, R028: certification (ISO 27001, 27701) | Operator | |

The repository also provides a Requirement Adoption Traceability Matrix template (xlsx: evidence per requirement, evidence type, responsible actor). Fill it in once the implementing act is out and use it as the formal conformity record.

### To do

**Finish the smoke test** (in this order)
- [x] HDAB issues the permit (allowed tool `mock_tool`) and downloads the application documents
- [x] Researcher opens the datasets in the project ("Open datasets in project"): check that hard links work across the Windows bind mount
- [x] `mock_tool:latest` image built locally (`bash scripts/build_tools.sh`)
- [x] Set `FRONTEND_HOST_PATH` for the engine and run the tool on the linked data (expect `.results.json` in the run folder)
- [x] Researcher requests release of a result file; HDAB reviews and authorises it; researcher downloads it. Before authorisation the download must be refused
- [ ] Schedule `scripts/ehds_expire.php` (permit and release expiry)

**Functional improvements for the demo**
- [x] **Shared research projects (first version).** Every new application creates its own project, owned by a dedicated account that nobody logs in with, created when the HDAB approves the permit. The applicant is the **principal investigator (PI)** (the role belongs to the permit, so one person can be PI in one project and an investigator in another); the e-mails in "Other investigators" are **investigators**. Each person opens the project from *Permits & results* ("Open project"); inside, everyone sees and works on the same files, runs the allowed tools and requests releases under their own name (a banner shows the project and role, "Leave project" goes back). Only the PI opens the datasets in the project and edits its name and description; creating, deleting or switching projects is blocked inside. Every audit entry made inside records the person, the project and the role. A member removed from the permit, or a revoked or expired permit, sends the person back to their own workspace on the next request. Because each permit has its own owner account, a tool job only sees that project's files (this also narrows the container-mount gap below), and datasets of one permit cannot be used in another project. Older permits created in the researcher's own project keep working as before. Still open: the PI proposing team changes that the HDAB approves (see permit amendments), showing every member's running jobs, a "leave all sessions" cleanup if two browsers use the same account, and the per-permit pseudonyms below.
- [ ] **E-mail notifications of pending tasks.** openVRE already has `sendEmail()` (`phplib/mail.inc.php`, PHPMailer over SMTP with `MAIL_HOST`, `MAIL_USER`, `MAIL_PASS`). Send a message at each hand-over: dataset uploaded or re-uploaded (to the HDAB), dataset decision (to the holder), access application submitted (to the HDAB), permit decision (to the researcher), release requested (to the HDAB), release decision (to the researcher), and permits about to expire or expired (to the researcher and the HDAB, from `scripts/ehds_expire.php`). Recipients: a configurable HDAB mailbox (e.g. `EHDS_HDAB_MAIL`) or all users with the `ehds-hdab` role. Notes: `sendEmail()` forces SSL on port 465, so the local demo needs a plain-SMTP option plus a catch-all test mailbox container (e.g. Mailpit) so nothing is really sent; messages must not contain dataset content or personal data, only a link and a task type; log each notification in the audit log. Nice addition: a pending-tasks counter on the EHDS menu entry.
- [ ] **Permit amendments.** An issued permit is currently fixed. Add a way to change it while it is active, for example to allow another tool or to add a dataset to the project. The researcher submits an amendment request with a justification (add tool, add dataset, extend the end date within the 10-year limit, add or remove an authorised person). The HDAB approves or refuses it. On approval the permit gets a new version and the previous version is kept (full history, with who decided what and when). An added dataset must already be approved by the HDAB and then appears in the project as read-only links; an added tool becomes launchable; a removed dataset or tool is torn down like a revocation. Open results releases are unaffected. All steps go to the audit log, and the HDAB can also amend or restrict a permit on its own initiative (e.g. after an incident).
- [ ] **Researcher's own code (script runner) instead of pre-registered tools.** Researchers should be able to run their own analysis inside the secure environment, not only tools an administrator registered. Two options: (A) researchers propose a tool for their project (image and definition) and the HDAB reviews and allows it; (B) a generic Python/R script runner: the researcher writes or uploads a script and runs it on the project's data. Option B is the closer fit to a secure processing environment and removes the HDAB's burden of vetting every tool, so build it first. Needs: curated base images (Python and R with an approved package set, no internet), the script stored versioned with its sha256, resource limits, datasets mounted read-only and a single results folder that is writable, all output going through the HDAB release step, and the script and its hash attached to each release request so the HDAB can see what produced the output. The permit allows the runner (and its languages) like any other tool. **Prerequisite: the container hardening below.** Arbitrary researcher code on today's containers (privileged, Docker socket, shared network, whole-user mount) would defeat the secure environment.
- [x] **Researcher's own (imported) files.** Files the researcher uploads (Get Data: from the computer, a URL or a remote source) are recorded with size, modification time and SHA-256. While a file is unchanged it can be opened and downloaded without HDAB release; if a tool or script modifies it, it becomes controlled like any result (the hash also catches a file edited back to the same size and date). The HDAB sees every imported file in *Imported files*, can download it to check it, and sees whether it is still unchanged. Imports and reviews are in the audit log. Still open: a per-permit HDAB option "researcher may import files", and releasing job logs (researchers cannot read their own job logs because logs can leak data; decide between HDAB release on request or a sanitised status and error summary).
- [ ] **Pseudonymisation per permit (per project).** Today the HDAB key is per dataset, so every researcher gets the same pseudonyms for a dataset. Derive the key from dataset and permit (or project), so each permit receives its own pseudonyms: researchers' data cannot be linked across projects, and a leaked copy can be traced to the permit it came from. Needs a treated copy per permit (or treatment at link time) instead of one published copy per dataset, and a decision on whether the HDAB can map pseudonyms across permits when a linkage is authorised.
- [ ] **Data quality and utility label (Art. 78 EHDS).** Holders may apply the label to datasets offered through the HDAB (mandatory for publicly funded datasets); the HDAB must check and revoke a label that looks inaccurate. Six areas: documentation, technical quality (completeness, uniqueness, accuracy, validity, timeliness, consistency), quality management, coverage, access and provision times, modifications and linkage. The Commission sets the label's visual and technical specification by implementing act on 26 March 2027, so keep the structure flexible. Plan: (1) automatic technical quality for CSV at upload (per column % missing, duplicate rows, share of values fitting the declared type, date range), shown to the holder next to the classification step; (2) a holder declaration form for the other areas; (3) HDAB review that accepts or revokes the label, recorded in the audit log; (4) show completeness and k-anonymity before and after the HDAB treatments, so the cost in utility is visible; (5) show the label in the researcher's application, so quality can be judged before applying. Start with (1).
- [ ] **HealthDCAT-AP export of the dataset catalogue.** The metadata standard the EHDS prescribes; also the common ground with EOSC.
- [ ] **Controller and processor roles in the documentation.** State who is controller (data user for the analysis, holder for the source data) and who is processor (the operator), as GDPR accountability requires.
- [ ] **Authentication.** Enforce and document MFA in Keycloak; confirm idle-session locking; keep the OIDC set-up compatible with eIDAS and AARC / Life Science Login.
- [ ] **Further reference checklist.** Compare with SATRE (trusted research environment specification) and the EOSC-ENTRUST blueprint once the SPE implementing act is out (27 March 2027), and rerun the conformity table.
- [ ] **Demo set-up that does not depend on the network.** `KEYCLOAK_SERVER=http://host.docker.internal:9099` breaks whenever the computer's IP address changes (Docker Desktop keeps an entry for that name in the Windows hosts file, and it can point to an old IP address, so the browser times out on login). Fix prepared but not applied: use `http://keycloak.localhost:9099` instead. Browsers send any `*.localhost` name to the same machine, and `docker-compose.yml` maps the name to the host for the `front_end` and `bao-server` containers (`extra_hosts: "keycloak.localhost:host-gateway"`). Needs a recreated Keycloak container (check that the users in the `keycloak_data` volume survive), a changed `.env`, and updated README set-up lines. Test on a second machine and on another network before the next demo.
- [ ] **Output rules (SDC) and automation of the HDAB review (ENTRUST R013, R057, R062).** Write down the disclosure-control rules for results (for example minimum cell counts, no individual-level rows) and show an automatic pre-check next to each release request, so the HDAB confirms rather than discovers. Consider also checking at job submission.
- [ ] **PI as first-level check of releases (ENTRUST blueprint).** ENTRUST makes the PI the output and input approver. Under the EHDS the HDAB must still verify (EHDSR-13), so the PI could only be a first step before the HDAB, not a replacement.
- [ ] **Researcher training and certification record (ENTRUST R014, R047; D7.4 OPR-24).** A flag or record, checked before a permit is issued, that the person completed the HDAB's safe-researcher training.
- [ ] **Archiving for reproducibility, backup and persistent IDs (ENTRUST R009, R025, R034, R010).** Archive the code, parameters and intermediate results of each project for the retention period, with a documented backup, and give datasets persistent identifiers for citation.
- [ ] **Misuse alerts (ENTRUST R041).** Alert the HDAB on unusual activity, for example many release requests, repeated denied downloads or access outside working hours.
- [ ] **Privacy of the audit log (ENTRUST R065).** Review what the log stores about people (e-mail, IP address), who can read it and how long it is kept.
- [ ] **Matrix for conformity evidence.** Fill in the ENTRUST adoption traceability matrix once the SPE implementing act is out (27 March 2027).
- [ ] **Seal release requests by hash (found while comparing with Azure TRE's airlock).** A release request records the SHA-256 of every file, but the HDAB's approval (`ehdsDecideRelease`) and the download check only compare size and modification time. A file changed to the same size and date would pass, and tool code in today's privileged containers can set the date. Compare the hash at approval and at download, and refuse if it differs. Add the negative test (file changed after the request is refused).
- [ ] **Permitted and prohibited purposes (Art. 53 and 54 EHDS).** The application only requires a free-text purpose (Art. 68(10)(b)). Add a list of the permitted purposes to choose from, a warning or block for the prohibited ones, and show the chosen purposes to the HDAB. A demo project, [MinimumViableHealthDataspacev2](https://github.com/ma3u/MinimumViableHealthDataspacev2), tests this kind of enforcement.
- [ ] **Machine-readable permit conditions.** Express permit conditions (purpose, duration, allowed tools and actions) in a standard form such as ODRL, as that demo does, so they can be exchanged and checked automatically.
- [ ] **Malware scan** of imported files and of released results before the HDAB or the researcher opens them (an optional step in Azure TRE's airlock, with a "blocked by scan" state).
- [ ] **Release request states and cancellation.** Azure TRE's airlock has Draft, Submitted, In-Review, Approved, Rejected, Cancelled and Blocked By Scan, with cancellation by the requestor before a decision. Compare with our states and add cancellation if missing.
- [ ] **Decide whether researcher imports need approval.** Azure TRE sends imports through the airlock too, and ENTRUST R049 asks for import requests in the application. Related to the per-permit "researcher may import files" option above.
- [ ] **Package mirror for the script runner.** Azure TRE gives each workspace mirrors of PyPI and CRAN so researchers get software without open internet (ENTRUST R006 and R037). The script runner needs the same: an approved, mirrored package set inside the environment.
- [ ] Workflow diagram on the role pages: shipped; review wording and article references with a legal reviewer.
- [x] **Variable classification and HDAB treatment** (built, see the workflow above). Possible extensions: automatic detection of likely identifiers from column names and values (the holder stays in control), more methods (noise, microaggregation, l-diversity or t-closeness checks), treatment of files other than CSV/TSV, a configurable k threshold per permit, and a second approver for access to the original files.

**Audit log: integrity, export and reports**
The audit trail is the Mongo collection `ehds_audit` (timestamp, event, actor e-mail and internal ID, IP, context). Today the application only appends to it, but nothing in the database enforces that, there is no export, and the HDAB page shows only the last 50 entries.
- [ ] **Export.** HDAB-only download of the log as CSV and JSON, filtered by date range, user, event type, dataset, permit or project. Each export is itself an audit event.
- [ ] **Reports.** Generate reports from the log, for example per permit (who accessed what, tools launched, files released and when), per dataset, per user, and periodic summaries (permits issued, refused and expired; releases authorised and refused; average decision times). Output as PDF or HTML and CSV, with the period and a hash of the data they were generated from.
- [ ] **Search and paging** in the HDAB view instead of the fixed last 50 entries.
- [ ] **Tamper evidence.** A Mongo role that can only insert into `ehds_audit` (no update or delete), a hash chain (each entry stores the hash of the previous one) with a verification check, and shipping a copy to separate storage.
- [ ] **Retention and backup.** Keep entries at least 1 year (Art. 73(1)(e)), with a documented backup and restore procedure.

**Security hardening (secure processing environment, Art. 73)**
Tool jobs run as Docker containers (`Tooljob.php`), and the current setup is not isolated enough for real health data:
- **safeVRE.** The openVRE developers announced safeVRE, a version of openVRE that meets the security measures, at the Impact-Data meeting in Madrid (Monday 14 December 2026). Nothing is public yet. The items below depend on it: when it is released, check whether it covers container isolation, no open connections from project environments, non-root tools with resource limits, interactive sessions (RStudio) and registration of files written inside a session, and drop what it covers here. Keep our EHDS layer (permits, HDAB steps, egress gates, audit) and test that the gates still hold on top of it. Until then the current set-up is for demos only.
- [ ] The container mounts the user's **whole** data directory, so a job in one project can read and write the user's other projects. Mount only the active project's folder, with the dataset links read-only.
- [ ] Containers run `--privileged` with `/var/run/docker.sock` mounted, so a tool can start other containers and reach the host and other users' data. Remove both.
- [ ] Containers join the same Docker network as Mongo and the front end, with no egress limits. Use an isolated network with no internet and no access to internal services.
- [ ] Run tools as a non-root user and set CPU and memory limits.
- [ ] Note: the UI gates (download, view, move, launch inputs) do not protect against code running inside a tool container; this hardening does.



# Open Virtual Research Environment core development (openVRE-core-dev)

OpenVRE (Open Virtual Research Environment) is an open-source, cloud-based platform designed to facilitate the creation, 
management and customization of Virtual Research Environments (VREs). OpenVRE bridges the gap between HPC resources, 
sensitive data infrastructures and analytical tools and workflows, providing a flexible environment that enables secure 
data access, scalable computation and collaboration.

This repository contains the source code for the openVRE core development version, which includes the core components of
the platform. Other software pieces such as the tools and data are specific to each openVRE deployment.

A production-ready version of openVRE can be found in the [openVRE](https://github.com/inab/openVRE) repository. It also
includes complete documentation of the platform at the repository [wiki](https://github.com/inab/openVRE/wiki).

This documentation may not correspond with the production version repository documentation.

For installation, check the [Install](https://github.com/inab/openVRE-core-dev/tree/dev/Install.md) documentation. 

After the installation is complete, you can access the platform at the following URL: [http://localhost:8088](http://localhost:8088).

