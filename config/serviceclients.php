<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/*
 * Service clients (Serviceclient): the kinds of service that may sign in with
 * client_credentials, and the scopes each kind's client gets when it is
 * created without its own list. Every kind gets serviceclient.rotate, so
 * each service can rotate its own secret. See docs/architecture/rbac/decisions.md
 * (D-062, D-063, D-068, D-072, D-088). A kind may list the resources and fields it
 * indexes (`introspectReadable`), which introspection judges for it (D-085).
 */
$config['serviceClients'] = array(
    'kinds' => array(
        // A Talos runtime: acts for the agents it runs and reads their work, reports their blocks and
        // hand-offs (Agent runtime D-001) and its machine health (Runtime D-020).
        'runtime' => array(
            'scopes' => array(
                'agent.delegate', 'agent.read', 'project.read', 'issue.read',
                'agent.get', 'agentspec.get', 'agenttool.get', 'agentskill.get', 'skill.get', 'workspace.get', 'repository.get',
                'agentblock.get', 'agentblock.create', 'agentblock.update', 'agentevent.get', 'agentevent.create',
                'runtimehealth.create', 'runtimehealth.get', 'serviceclient.rotate',
            ),
        ),
        // The Hermes relay: checks the tokens of the sockets it serves, and
        // posts the ticks of the named schedules (Schedules D-001) and its clock
        // heartbeat (Schedules D-002).
        'hermes' => array(
            'scopes' => array('token.introspect', 'serviceclient.rotate', 'clocktick.create'),
        ),
        // The Ares AI service: reads the semantic text of searchable records
        // and stores their embeddings (D-072), and lists the records whose
        // embedding is pending (search D-009). Searchable today: issues.
        // Clio, the doc agent in Ares (D-088): acts for its agent in Ask and Review
        // (agent.delegate, D-067/D-080) and, for a proactive run, reads the doc,
        // the people who opted out, the project's AI settings and its agent.
        'ares' => array(
            'scopes' => array('issue.get', 'issue.update', 'searchpending.get', 'projectai.get',
                'doc.get', 'docaioptout.get', 'agent.get', 'agent.delegate', 'serviceclient.rotate'),
        ),
        // The Mnemosyne knowledge service: checks the tokens of its callers and reads
        // the repositories, workspaces and projects they may see (D-079).
        'mnemosyne' => array(
            'scopes' => array('token.introspect', 'repository.get', 'workspace.get', 'project.get',
                'issue.get', 'comment.get', 'doc.get', 'doccontent.get', 'projectai.get', 'serviceclient.rotate'),
            // What Mnemosyne indexes: introspection tells it whether a caller's
            // token may read each of these resources and fields (D-085).
            'introspectReadable' => array(
                'issue' => array('subject', 'description'),
                'comment' => array('comment'),
                'doc' => array('title'),
                'doccontent' => array('plainText', 'html'),
            ),
        ),
        // The observability service (Grafana watchdog): reads the runtime's
        // overdue expectations through Gaia (Clock D-004) and the agents'
        // blocks and events (Agent runtime D-001).
        'observability' => array(
            'scopes' => array('runtimeoverdue.get', 'runtimelane.get', 'agentblock.get', 'agentevent.get', 'runtimehealth.get', 'serviceclient.rotate'),
        ),
    ),
    // Enrollment (Serviceenrollment, D-066): how long a request waits for an
    // admin and its secret, and how many requests one IP address may make in
    // a window.
    'enrollment' => array(
        'ttlMinutes' => 15,
        'requestsPerIp' => (int) (getenv('SERVICE_ENROLLMENT_REQUESTS_PER_IP') ?: 5),
        'windowMinutes' => 15,
    ),
);

return $config;
