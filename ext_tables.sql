# One row per TYPO3 site connected to a NOVA site. A TYPO3 install can host several.
# Secrets are stored encrypted (Classes/Connection/SecretBox.php); never log or render them.
CREATE TABLE tx_novapublishing_connection (
    uid int(11) unsigned NOT NULL auto_increment,
    typo3_site varchar(255) DEFAULT '' NOT NULL,
    base_url varchar(255) DEFAULT '' NOT NULL,
    nova_site_id char(36) DEFAULT '' NOT NULL,
    token_encrypted text,
    webhook_secret_encrypted text,
    posting_be_user int(11) unsigned DEFAULT '0' NOT NULL,
    parent_page int(11) unsigned DEFAULT '0' NOT NULL,
    publication_policy varchar(32) DEFAULT 'draft_only' NOT NULL,
    paused tinyint(1) unsigned DEFAULT '0' NOT NULL,
    discovery_cursor text,
    last_discovery_at int(11) unsigned DEFAULT '0' NOT NULL,
    created int(11) unsigned DEFAULT '0' NOT NULL,
    updated int(11) unsigned DEFAULT '0' NOT NULL,

    PRIMARY KEY (uid),
    UNIQUE KEY site_scope (typo3_site, base_url, nova_site_id)
);

# A verified content.ready notification. Recorded before the 2xx; drained by the worker.
CREATE TABLE tx_novapublishing_wake (
    uid int(11) unsigned NOT NULL auto_increment,
    connection int(11) unsigned DEFAULT '0' NOT NULL,
    content_id varchar(64) DEFAULT '' NOT NULL,
    received_at int(11) unsigned DEFAULT '0' NOT NULL,
    drained_at int(11) unsigned DEFAULT '0' NOT NULL,

    PRIMARY KEY (uid),
    KEY pending (connection, drained_at)
);

# One row per discovered delivery announcement. Persisted before the cursor advances.
CREATE TABLE tx_novapublishing_job (
    uid int(11) unsigned NOT NULL auto_increment,
    connection int(11) unsigned DEFAULT '0' NOT NULL,
    delivery_id char(36) DEFAULT '' NOT NULL,
    content_item_version_id varchar(32) DEFAULT '' NOT NULL,
    source_sha256 char(64) DEFAULT '' NOT NULL,
    announced_at varchar(40) DEFAULT '' NOT NULL,
    state varchar(32) DEFAULT 'discovered' NOT NULL,
    attempt_id char(36) DEFAULT '' NOT NULL,
    delivery_etag varchar(70) DEFAULT '' NOT NULL,
    raw_snapshot longblob,
    operation_marker char(36) DEFAULT '' NOT NULL,
    native_ref varchar(255) DEFAULT '' NOT NULL,
    last_error text,
    retry_at int(11) unsigned DEFAULT '0' NOT NULL,
    created int(11) unsigned DEFAULT '0' NOT NULL,
    updated int(11) unsigned DEFAULT '0' NOT NULL,

    PRIMARY KEY (uid),
    KEY queue (connection, state, retry_at),
    KEY delivery (connection, delivery_id)
);

# Outbox: every lifecycle event is persisted before it is POSTed and replayed byte-for-byte.
CREATE TABLE tx_novapublishing_event (
    uid int(11) unsigned NOT NULL auto_increment,
    job int(11) unsigned DEFAULT '0' NOT NULL,
    event_id char(36) DEFAULT '' NOT NULL,
    kind varchar(32) DEFAULT '' NOT NULL,
    body mediumtext,
    status varchar(16) DEFAULT 'pending' NOT NULL,
    attempts int(11) unsigned DEFAULT '0' NOT NULL,
    next_try int(11) unsigned DEFAULT '0' NOT NULL,
    last_response text,

    PRIMARY KEY (uid),
    UNIQUE KEY event_id (event_id),
    KEY outbox (status, next_try)
);

# A saved layout (editor-facing), per TYPO3 site so it can exist before a connection does.
# Rules are JSON keyed by table:uid:field of the example.
CREATE TABLE tx_novapublishing_layout (
    uid int(11) unsigned NOT NULL auto_increment,
    typo3_site varchar(255) DEFAULT '' NOT NULL,
    name varchar(255) DEFAULT '' NOT NULL,
    nova_page_type varchar(64) DEFAULT '' NOT NULL,
    destination varchar(64) DEFAULT 'pages' NOT NULL,
    example_uid int(11) unsigned DEFAULT '0' NOT NULL,
    sys_language_uid int(11) DEFAULT '0' NOT NULL,
    route_prefix varchar(255) DEFAULT '' NOT NULL,
    storage_pid int(11) unsigned DEFAULT '0' NOT NULL,
    current_revision int(11) unsigned DEFAULT '0' NOT NULL,
    created int(11) unsigned DEFAULT '0' NOT NULL,
    updated int(11) unsigned DEFAULT '0' NOT NULL,

    PRIMARY KEY (uid),
    KEY example (typo3_site, destination, example_uid)
);

# Frozen revision: captured structure + rules + the template identity posting-service confirmed.
# Deliveries released against a revision keep using it even if the example is edited or deleted.
CREATE TABLE tx_novapublishing_layout_revision (
    uid int(11) unsigned NOT NULL auto_increment,
    layout int(11) unsigned DEFAULT '0' NOT NULL,
    revision int(11) unsigned DEFAULT '0' NOT NULL,
    captured_structure longtext,
    rules longtext,
    remote_template_id char(36) DEFAULT '' NOT NULL,
    remote_revision int(11) unsigned DEFAULT '0' NOT NULL,
    synced_at int(11) unsigned DEFAULT '0' NOT NULL,
    created int(11) unsigned DEFAULT '0' NOT NULL,

    PRIMARY KEY (uid),
    UNIQUE KEY layout_revision (layout, revision),
    KEY remote (remote_template_id, remote_revision)
);

# Operation marker on pages created by NOVA (see Configuration/TCA/Overrides/pages.php).
CREATE TABLE pages (
    tx_novapublishing_operation char(36) DEFAULT '' NOT NULL,
    KEY tx_novapublishing_operation (tx_novapublishing_operation)
);

CREATE TABLE tx_news_domain_model_news (
    tx_novapublishing_operation char(36) DEFAULT '' NOT NULL,
    KEY tx_novapublishing_operation (tx_novapublishing_operation)
);
