<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/*
 * Read-only daily AI usage of a doc (Docs AI D-015): one row per project, doc, day (UTC) and run kind, counted from
 * the log itself (Docassist, Docassistdecision, Docaioptout) with no separate metrics store.
 *
 * - id: a uuid derived from the key (md5 of "<projectId>:<docId>:<day>:<runKind>"), stable across reads.
 * - runKind: 'asked' for the ask and review runs a person starts, 'proactive' for the runs Clio starts on its own.
 * - runs / rejectedRuns: the Docassist rows of that day and kind, and those of them refused over a limit (D-011).
 * - inputTokens / outputTokens / costUsd: the usage of those runs (a run without usage counts 0).
 * - accepted / edited / rejected / expired: the decisions on the suggestions of those runs, counted on the day of
 *   their run, whenever they arrived.
 * - optOuts: the opt-outs of the doc made that day, including the ones withdrawn since. An opt-out only stops
 *   proactive runs (D-014), so it is counted on the proactive row; a day with opt-outs and no proactive run has a
 *   proactive row with runs 0.
 * - optedOutNow: the people opted out of the doc now, the same on every row of the doc (do not add it up).
 *
 * Days come from dateCreated, which Gaia writes in UTC; log rows without one are left out. Rows of deleted docs, and
 * rows logged under a project the doc is no longer in, are left out, so the ACL project is always the doc's own. The
 * log stays the source of truth: the route is GET only.
 */
$models['Docassisttotal'] = array(
    'tableName' => 'docassisttotals',
    'viewSql' => 'WITH "Decision" AS (
                    SELECT "docassistId",
                      COUNT(*) FILTER (WHERE outcome = \'accepted\') AS accepted,
                      COUNT(*) FILTER (WHERE outcome = \'edited\') AS edited,
                      COUNT(*) FILTER (WHERE outcome = \'rejected\') AS rejected,
                      COUNT(*) FILTER (WHERE outcome = \'expired\') AS expired
                    FROM docassistdecisions
                    WHERE deleted = \'0\'
                    GROUP BY "docassistId"
                  ), "Run" AS (
                    SELECT "Docassist"."projectId", "Docassist"."docId", "Docassist"."dateCreated"::date AS day,
                      CASE WHEN "Docassist".kind = \'proactive\' THEN \'proactive\' ELSE \'asked\' END AS "runKind",
                      COUNT(*) AS runs,
                      COUNT(*) FILTER (WHERE "Docassist".status = \'rejected\') AS "rejectedRuns",
                      SUM(COALESCE("Docassist"."inputTokens", 0)) AS "inputTokens",
                      SUM(COALESCE("Docassist"."outputTokens", 0)) AS "outputTokens",
                      SUM(COALESCE("Docassist"."costUsd", 0)) AS "costUsd",
                      SUM(COALESCE("Decision".accepted, 0)) AS accepted,
                      SUM(COALESCE("Decision".edited, 0)) AS edited,
                      SUM(COALESCE("Decision".rejected, 0)) AS rejected,
                      SUM(COALESCE("Decision".expired, 0)) AS expired
                    FROM docassists AS "Docassist"
                    LEFT JOIN "Decision" ON "Decision"."docassistId" = "Docassist".id
                    WHERE "Docassist".deleted = \'0\' AND "Docassist"."dateCreated" IS NOT NULL
                    GROUP BY 1, 2, 3, 4
                  ), "OptOut" AS (
                    SELECT "projectId", "docId", "dateCreated"::date AS day, \'proactive\' AS "runKind",
                      COUNT(*) AS "optOuts"
                    FROM docaioptouts
                    WHERE "dateCreated" IS NOT NULL
                    GROUP BY 1, 2, 3
                  ), "OptedOutNow" AS (
                    SELECT "docId", COUNT(DISTINCT "userId") AS total
                    FROM docaioptouts
                    WHERE deleted = \'0\'
                    GROUP BY "docId"
                  ), "Key" AS (
                    SELECT "projectId", "docId", day, "runKind" FROM "Run"
                    UNION
                    SELECT "projectId", "docId", day, "runKind" FROM "OptOut"
                  )
                  SELECT md5("Key"."projectId" || \':\' || "Key"."docId" || \':\' || "Key".day::text || \':\'
                      || "Key"."runKind")::uuid::varchar AS id,
                    "Key"."projectId" AS "projectId",
                    "Key"."docId" AS "docId",
                    "Key".day AS day,
                    "Key"."runKind" AS "runKind",
                    COALESCE("Run".runs, 0)::int AS runs,
                    COALESCE("Run"."rejectedRuns", 0)::int AS "rejectedRuns",
                    COALESCE("Run"."inputTokens", 0)::int AS "inputTokens",
                    COALESCE("Run"."outputTokens", 0)::int AS "outputTokens",
                    COALESCE("Run"."costUsd", 0)::float8 AS "costUsd",
                    COALESCE("Run".accepted, 0)::int AS accepted,
                    COALESCE("Run".edited, 0)::int AS edited,
                    COALESCE("Run".rejected, 0)::int AS rejected,
                    COALESCE("Run".expired, 0)::int AS expired,
                    COALESCE("OptOut"."optOuts", 0)::int AS "optOuts",
                    COALESCE("OptedOutNow".total, 0)::int AS "optedOutNow"
                  FROM "Key"
                  INNER JOIN doc AS "Doc" ON "Doc".id = "Key"."docId" AND "Doc"."projectId" = "Key"."projectId"
                    AND "Doc".deleted = \'0\'
                  LEFT JOIN "Run" ON "Run"."projectId" = "Key"."projectId" AND "Run"."docId" = "Key"."docId"
                    AND "Run".day = "Key".day AND "Run"."runKind" = "Key"."runKind"
                  LEFT JOIN "OptOut" ON "OptOut"."projectId" = "Key"."projectId" AND "OptOut"."docId" = "Key"."docId"
                    AND "OptOut".day = "Key".day AND "OptOut"."runKind" = "Key"."runKind"
                  LEFT JOIN "OptedOutNow" ON "OptedOutNow"."docId" = "Key"."docId"',
    'isView' => true,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_DOCASSISTTOTALS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_DOCASSISTTOTALS_PROJECT',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'docId' => array(
            'name' => 'docId',
            'label' => 'LBL_DOCASSISTTOTALS_DOC',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'day' => array(
            'name' => 'day',
            'label' => 'LBL_DOCASSISTTOTALS_DAY',
            'type' => 'date',
            'null' => false,
        ),
        'runKind' => array(
            'name' => 'runKind',
            'label' => 'LBL_DOCASSISTTOTALS_RUN_KIND',
            'type' => 'varchar',
            'length' => '10',
            'null' => false,
        ),
        'runs' => array(
            'name' => 'runs',
            'label' => 'LBL_DOCASSISTTOTALS_RUNS',
            'type' => 'int',
            'null' => false,
        ),
        'rejectedRuns' => array(
            'name' => 'rejectedRuns',
            'label' => 'LBL_DOCASSISTTOTALS_REJECTED_RUNS',
            'type' => 'int',
            'null' => false,
        ),
        'inputTokens' => array(
            'name' => 'inputTokens',
            'label' => 'LBL_DOCASSISTTOTALS_INPUT_TOKENS',
            'type' => 'int',
            'null' => false,
        ),
        'outputTokens' => array(
            'name' => 'outputTokens',
            'label' => 'LBL_DOCASSISTTOTALS_OUTPUT_TOKENS',
            'type' => 'int',
            'null' => false,
        ),
        'costUsd' => array(
            'name' => 'costUsd',
            'label' => 'LBL_DOCASSISTTOTALS_COST_USD',
            'type' => 'float',
            'null' => false,
        ),
        'accepted' => array(
            'name' => 'accepted',
            'label' => 'LBL_DOCASSISTTOTALS_ACCEPTED',
            'type' => 'int',
            'null' => false,
        ),
        'edited' => array(
            'name' => 'edited',
            'label' => 'LBL_DOCASSISTTOTALS_EDITED',
            'type' => 'int',
            'null' => false,
        ),
        'rejected' => array(
            'name' => 'rejected',
            'label' => 'LBL_DOCASSISTTOTALS_REJECTED',
            'type' => 'int',
            'null' => false,
        ),
        'expired' => array(
            'name' => 'expired',
            'label' => 'LBL_DOCASSISTTOTALS_EXPIRED',
            'type' => 'int',
            'null' => false,
        ),
        'optOuts' => array(
            'name' => 'optOuts',
            'label' => 'LBL_DOCASSISTTOTALS_OPT_OUTS',
            'type' => 'int',
            'null' => false,
        ),
        'optedOutNow' => array(
            'name' => 'optedOutNow',
            'label' => 'LBL_DOCASSISTTOTALS_OPTED_OUT_NOW',
            'type' => 'int',
            'null' => false,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
    ),
    'foriegnKeys' => array(),
    'triggers' => array(),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'project' => array(
                'primaryKey' => 'projectId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Project',
                'relatedKey' => 'id',
            ),
            'doc' => array(
                'primaryKey' => 'docId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Doc',
                'relatedKey' => 'id',
            ),
        ),
    ),
    // Record-scoped through the doc's project; reading is authorized by doc.get (permission map, rbac D-075), so
    // whoever can see a doc sees its AI usage. GET is the only route.
    'acl' => [
        'groups' => ['Project'],
        'groupKeys' => [
            'Project' => 'projectId',
        ],
        'permissions' => [
            'get' => 'doc.get',
        ],
    ],
);

return $models;
