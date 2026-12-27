-- Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
--
-- Application settings (Setting model, table `settings`).
-- The migration creates the table; this seed creates the rows the Settings API reads and updates.
-- Idempotent: safe to run on every environment and every deploy.
--   psql -d <database> -f db/seeds/settings.sql
-- Values start empty: email falls back to the SMTP_* env vars, limits to config/limits.php, until a value is saved.
-- IDs are deterministic (uuid5 of the setting name) so every environment has the same rows.

INSERT INTO settings (id, name, "groupName", "settingValue", secure, "dateCreated", "dateModified", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName")
VALUES
    ('d3ed81e7-bfc2-5382-8032-b2b17c450039', 'email.smtpHost', 'email', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('dd8caf82-9091-573c-b753-576346dd9500', 'email.smtpPort', 'email', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('fa6c9c5d-bc32-596b-90db-5ead3ddc6009', 'email.smtpEncryption', 'email', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('23131b90-65c9-5b8d-992f-50949a0d06c1', 'email.smtpUsername', 'email', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('ee0416ea-a6ce-5e83-abcb-ab0a5cefa53f', 'email.smtpPassword', 'email', NULL, TRUE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('b4d38728-4a3a-50bb-a67d-fd2b7e940b68', 'email.fromName', 'email', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('b727da8f-a3fd-5913-b74a-2afcb43a9d62', 'email.fromEmail', 'email', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
-- Limits (Limits D-001): the system layer of the limits catalog. Empty = the config default (config/limits.php).
    ('c6a36db7-affe-5827-9c7f-8eda62d51587', 'external.connectTimeoutSeconds', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('31e3ed45-162b-5239-b4be-2f1e78fe5898', 'external.totalTimeoutSeconds', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('ee68f84f-e1a3-5077-a238-d1aca272ac95', 'external.responseBytes', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('6162b774-7ae1-565f-b4e8-3103386d096e', 'job.timeBudgetSeconds', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('f454e692-85ee-5f1e-a4cf-e294fbbf0613', 'lease.durationSeconds', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('b435bdcf-800c-592b-aabf-b143b31d2ab6', 'retry.maxAttempts', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('18aa982c-897d-505a-a0a6-c11e6441356b', 'retry.windowSeconds', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('c87fced7-aaa2-5121-b39c-59cdd58d6e2b', 'backoff.baseSeconds', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('d3b79493-b1c9-5c46-b8fe-b6c088dce291', 'backoff.factor', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('6efde048-39de-5e83-ba61-3908e004e778', 'backoff.maxSeconds', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('f215f88c-abcf-5ee8-8be0-afe89fe0dbfe', 'circuit.pauseAfterFailures', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('54ad9dec-9cba-5904-bb2c-490fbf9ac7b1', 'circuit.disableAfterFailures', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('0a22c35c-e05e-5cbb-aeac-18a3a799d439', 'connection.concurrency', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('1c1b2ed2-ee06-5cca-b8ab-4525b08b2ac2', 'workspace.externalConcurrency', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('9804710c-1609-56fb-9db0-cd2d8728b058', 'workflow.runsPerHour', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('d3b91002-fa5e-5813-97a2-412cfdcabf65', 'workflow.itemsPerRun', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('bb5e76c5-e23d-5120-8d31-24e7e32b7e55', 'workflow.processingMinutesPer12h', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('a4409fa1-066a-51c0-8283-fc7da8b384fa', 'chain.maxDepth', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('7e703d41-953d-5fa8-8d0f-6321bedb81a8', 'chain.runsPer10Minutes', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('8551d8ed-03da-5890-ba56-bfd56ec17801', 'inbound.payloadBytes', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('ba22cd5e-ca6c-520c-94e2-96b87af1f85c', 'queue.ceiling', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('2ef1ec38-6b1c-51ad-ab6e-e977fd17a187', 'backpressure.webP95Ms', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('a9afae3a-d066-5734-a0ff-67c086ce508a', 'backpressure.dbPoolPercent', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('0d23f886-a5a5-59e1-8927-d3c8702e2fff', 'capacity.warnPercent', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('080d2a9c-3945-5335-915c-583f317f0b70', 'capacity.ceilingPercent', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('ed27b09f-5ac9-526d-913d-3cece9ce04ad', 'agent.health.maxLoadPerCpu', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('a8a76e9f-8dde-5e55-bc1f-d17c621879df', 'agent.health.staleSeconds', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('9c346184-aca5-5294-a23a-aec503bb29f2', 'agent.retry.contentionMinutes', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('32285a90-505d-535f-bae5-f87478a11101', 'agent.retry.serviceDownMinutes', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('d3e9bf4c-f97c-5fb1-91dc-db52fe02c469', 'agent.retry.serviceDownMaxMinutes', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('14c2839e-20d1-570d-a162-c98c98f83e57', 'agent.retry.rearmMinutes', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('8d64efff-b4b2-538a-9981-fe3fb183f255', 'agent.retry.maxRetries', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('278b7d3c-0503-5a56-bbdb-ce0891f63bce', 'agent.retry.windowMinutes', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan'),
    ('30eaae52-5a43-5460-b237-265208d58290', 'agent.blocker.windowMinutes', 'limits', NULL, FALSE, NOW(), NOW(), FALSE, '1', 'Hammad Hassan', '1', 'Hammad Hassan')
ON CONFLICT (name) DO NOTHING;
