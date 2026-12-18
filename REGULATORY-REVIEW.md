# Regulatory engineering review

CommunityEx is self-hosted discussion software. Use this map to assess a specific installation and proposed use. It provides no certification, legal opinion, regulatory approval or validation of a deployed system.

**Deployment boundary.** Keep regulated source records, formal approvals, customer banking data and payment instructions in systems qualified for those uses. A restricted forum can still receive sensitive information through posts, messages, profiles, imports and support cases. Define permitted content, train staff and arrange a response for material submitted in error.

## Evidence to collect from this build

Use synthetic records in an isolated installation. Run `php tests.php` and retain the version, configuration, test output, failures and corrective actions. The files below identify where to inspect the controls. Passing assertions establish only the behavior exercised under those test conditions.

| Control | Implementation and tests | Remaining work |
| --- | --- | --- |
| Restricted access | [Assurance.php](Assurance.php), [Forum.php](Forum.php) and [AssuranceTests.php](AssuranceTests.php) cover the restricted profile, encrypted-transport checks, two-step sign-in, 15-minute idle and 8-hour absolute session limits, and restrictions on browser uploads and imports. | Check actual TLS termination and trusted proxy configuration. Enroll and recover accounts securely. Test privileged, service, hosting and CLI access separately. |
| Change history | [Assurance.php](Assurance.php), [Actions.php](Actions.php) and [Database.php](Database.php) capture selected events, administrator records and earlier forum-post text. [AssuranceTests.php](AssuranceTests.php) checks linked record changes, wrong keys and missing checkpoints. | Map each relevant creation, edit, deletion, export and read to evidence. Other modules and direct storage operations have different coverage. Account ID 0 needs independent operator attribution. |
| Privacy cases | [Privacy.php](Privacy.php) and [PrivacyTests.php](PrivacyTests.php) cover notice and contact configuration, visibility choices, preference signals, requests, verification, holds and decisions. | Check identity independently, set and monitor due dates, contact the requester and track actions across services. Recording a decision alone performs no downstream work. |
| Export and account changes | [PrivacyExportTests.php](PrivacyExportTests.php) and [PrivacyErasureTests.php](PrivacyErasureTests.php) exercise verified cases, scope exclusions, confirmation, holds and rollback. See [PrivacyExport.php](PrivacyExport.php) and [PrivacyErasure.php](PrivacyErasure.php). | Review third-party information before delivery. Search additional records, attachments, archives and providers. Account changes leave potentially identifying history. Treat remaining links as personal data where re-identification is possible. |

**Audit failure modes.** Configure the restricted profile and a separately protected audit key before relying on sealing. Run `php console.php security-check` and `php console.php audit-verify`. Preserve each returned checkpoint in independently controlled storage. Verify again with `php console.php audit-verify SEQUENCE:SEAL` using a trusted earlier checkpoint. An internally consistent older database can pass an unanchored check. A compromised application and key can also undermine trust in subsequent events. A shared HMAC authenticates selected records within this trust boundary. It supplies neither an individual signature nor immutable retention. Stop relying on the log after a verification failure, preserve evidence and investigate before resuming.

## FDA electronic records and electronic signatures

Identify the applicable FDA recordkeeping rule and the records used to meet it. Assess scope, exemptions and system boundaries under [21 CFR Part 11, §§ 11.1–11.3](https://www.ecfr.gov/current/title-21/chapter-I/subchapter-A/part-11) and [FDA's scope and application guidance](https://www.fda.gov/regulatory-information/search-fda-guidance-documents/part-11-electronic-records-electronic-signatures-scope-and-application). The guidance describes enforcement discretion for certain provisions. Underlying recordkeeping obligations remain. Document whether access is controlled by those responsible for the records.

* **§§ 11.10 and 11.30.** Use the access and history tests above as inputs to a risk assessment. A regulated operator would still need documented validation for intended use, accurate complete copies, retention and retrieval, independent time-stamped change history, authorization and sequencing checks, controlled documentation and training. Assess additional open-system protections where applicable.
* **§§ 11.50, 11.70 and 11.100–11.300.** The forum has no regulated electronic-signature ceremony binding verified identity, time and meaning to an exact record. Login, moderation, approval buttons, course completion and audit seals must stay outside workflows requiring those signatures. Assess identity, signature controls and applicable certification duties separately.

## EU GMP and UK GxP

**EU GMP.** For medicinal-product manufacturing, assess intended use under the Commission's [Annex 11 on computerised systems](https://health.ec.europa.eu/document/download/8d305550-dd22-4dad-8463-2ddb4a1345f1_en?filename=annex11_01-2011_en.pdf). Check the [EudraLex Volume 4 index](https://health.ec.europa.eu/medicinal-products/eudralex/eudralex-volume-4_en) for the applicable revision. The engineering baseline here is the January 2011 revision.

Use [AssuranceTests.php](AssuranceTests.php) for selected access and change-history checks and [NativeStorageTests.php](NativeStorageTests.php) for attachment integrity and rollback. For sections 1–17, assign process and system owners, qualify infrastructure, assess suppliers, trace requirements to tests, verify conversions, review audit trails and change reasons, control releases and document periodic review. Rehearse recovery and readable archiving of records, metadata, external files and keys. The forum provides no qualified batch-release or electronic-signature workflow.

**MHRA.** Apply the relevant sector guidance alongside the [MHRA GxP data integrity guide](https://www.gov.uk/government/publications/guidance-on-gxp-data-integrity). For UK GLP, the MHRA identifies the OECD data integrity document as taking precedence. Assess attribution, readability, contemporaneous capture, originals, accuracy and completeness throughout the data lifecycle. [CmsImportTests.php](CmsImportTests.php) and [GalleryTests.php](GalleryTests.php) illustrate transformations. Text projection and image normalization can discard formatting, context and metadata. Preserve controlled originals and reconcile omissions. A forum copy alone cannot establish a verified true copy.

## US banking

Determine the charter, regulator, customer-information scope and service-provider role first. Distinguish applicable rules from supervisory guidance.

* [12 CFR Part 30, Appendix B](https://www.ecfr.gov/current/title-12/chapter-I/part-30/appendix-Appendix%20B%20to%20Part%2030) and the [FFIEC authentication guidance](https://www.occ.gov/news-issuances/bulletins/2021/bulletin-2021-36.html) inform review of information security, access and layered controls. Use [AssuranceTests.php](AssuranceTests.php) and [SecurityFlowTests.php](SecurityFlowTests.php). The institution owns its written security program, governance, risk assessment, independent testing, staff training, account reviews, network controls and secure disposal. Test recovery channels and privileged accounts under the institution's threat model.
* Follow the applicable [interagency third-party risk guidance](https://www.occ.gov/news-issuances/bulletins/2023/bulletin-2023-17.html) across planning, due diligence, contracts, monitoring and exit. Inventory hosting, mail, backup, authentication and support providers. Test data return, deletion and continuity. Check the final status of the [2026 proposed guidance](https://occ.gov/news-issuances/bulletins/2026/bulletin-2026-46.html) before deciding which guidance applies.
* Under [12 CFR §§ 53.2–53.4](https://www.ecfr.gov/current/title-12/chapter-I/part-53), a covered bank must ensure the OCC receives notice as soon as possible and within 36 hours of determining a notification incident occurred. A covered service provider has a separate duty to notify affected bank contacts as soon as possible upon determining a qualifying material disruption or degradation of covered services lasting or reasonably likely to last at least four hours. Do not wait four hours after that determination. The software does not classify or send these notices. Rehearse escalation, contacts and evidence capture.

## EU and UK privacy

For the [EU GDPR](https://eur-lex.europa.eu/eli/reg/2016/679/oj/eng/), assess territorial scope, controller and processor roles, legal bases, minimization, purpose, retention and transparency. Review Articles 5–6, 9, 12–22, 25, 28, 30, 32–35 and Chapter V as applicable. Inventory recipients, transfers, processors, backups and any sensitive data. Determine whether a data protection impact assessment is required.

Use the privacy tests above and [operator workflow](PRIVACY.md). The [EU rights-response period](https://commission.europa.eu/law/law-topic/data-protection/information-business-and-organisations/dealing-requests-individuals_en) is ordinarily one month, subject to the applicable extension and notice rules. Check exceptions and other people's rights before disclosure. A case hold blocks selected account operations. It cannot preserve every linked file, copy or backup. Record the basis for retention, review holds and reapply approved changes after recovery.

For an EU personal data breach, assess Article 33 notification promptly. Where required, the controller should notify the authority without undue delay and within 72 hours of awareness where feasible, documenting delays. Assess high-risk communication to affected people separately under Article 34. Processors must alert the controller without undue delay. The application has no automated breach determination or notification.

For UK processing, assess the UK GDPR and Data Protection Act 2018 as amended. Apply the [UK rights-request timing provisions](https://www.legislation.gov.uk/ukpga/2025/18/section/76) separately. Provide a complaint route, acknowledge covered complaints within 30 days, investigate and communicate outcomes without undue delay under [section 164A as inserted by the 2025 Act](https://www.legislation.gov.uk/ukpga/2025/18/section/103). A generic request queue needs a staffed complaint process and separate tracking.

## California privacy

Check coverage, thresholds, business and service-provider roles, exemptions and effective dates against the [CCPA as amended by CPRA](https://cppa.ca.gov/regulations/) and [California regulations](https://cppa.ca.gov/regulations/pdf/ccpa_regs_coic.pdf). Review notice at collection, sensitive-information uses, access, correction, deletion, authorized agents, nondiscrimination and any sale or sharing. Assess applicable risk assessment, cybersecurity audit and automated decision requirements separately.

Under § 7021, plan for acknowledgment within 10 business days for covered requests to know, delete or correct, and a response within 45 calendar days of receipt, subject to applicable exceptions and extensions. Track opt-out and limitation requests separately. [PrivacyTests.php](PrivacyTests.php) checks recognition of `Sec-GPC: 1`. Under § 7025, verify applicable opt-out signals across the proxy, account, analytics, advertising and downstream disclosures. A footer acknowledgment alone establishes no provider behavior.

## Deployment decision

Record the intended use, applicable rules, accountable owners, evidence, exceptions, residual risks, review dates and release decision. Reassess after significant changes to software, configuration, hosting, processing or applicable law. If controls essential to the proposed use remain unverified, keep that use outside the forum.
