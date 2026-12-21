<?php

// Loaded by src/ibase.php when the interbase extension is absent. Do not include it directly.

use FirebirdPure\Ibase\EventHandler;
use FirebirdPure\Ibase\Runtime as R;
use FirebirdPure\Service;

function ibase_connect(?string $database = null, ?string $username = null, ?string $password = null, ?string $charset = null, mixed $buffers = null, mixed $dialect = null, ?string $role = null, mixed $sync = null): mixed
{
    return R::connect('ibase_connect', $database, $username, $password, $charset, $buffers, $dialect, $role);
}

/** Same as ibase_connect(): there are no persistent links in this library. */
function ibase_pconnect(?string $database = null, ?string $username = null, ?string $password = null, ?string $charset = null, mixed $buffers = null, mixed $dialect = null, ?string $role = null, mixed $sync = null): mixed
{
    return R::connect('ibase_pconnect', $database, $username, $password, $charset, $buffers, $dialect, $role);
}

function ibase_close(mixed $link_identifier = null): bool
{
    return R::close($link_identifier);
}

function ibase_drop_db(mixed $link_identifier = null): bool
{
    return R::dropDb($link_identifier);
}

/** ibase_query([link], [transaction], query, ...bind) */
function ibase_query(mixed ...$args): mixed
{
    return R::query($args);
}

/** ibase_prepare([link], [transaction], query) */
function ibase_prepare(mixed ...$args): mixed
{
    return R::prepare($args);
}

function ibase_execute(mixed $query, mixed ...$bind_arg): mixed
{
    return R::execute($query, $bind_arg);
}

function ibase_free_query(mixed $query): bool
{
    return R::freeQuery($query);
}

function ibase_free_result(mixed $result): bool
{
    return R::freeResult($result);
}

function ibase_fetch_row(mixed $result, int $fetch_flags = 0): array|false
{
    return R::fetchRow('ibase_fetch_row', $result, $fetch_flags);
}

function ibase_fetch_assoc(mixed $result, int $fetch_flags = 0): array|false
{
    return R::fetchAssoc('ibase_fetch_assoc', $result, $fetch_flags);
}

function ibase_fetch_object(mixed $result, int $fetch_flags = 0): object|false
{
    $row = R::fetchAssoc('ibase_fetch_object', $result, $fetch_flags);
    return $row === false ? false : (object) $row;
}

function ibase_num_fields(mixed $query_result): int
{
    return R::numFields($query_result);
}

function ibase_num_params(mixed $query): int
{
    return R::numParams($query);
}

function ibase_field_info(mixed $query_result, int $field_number): array|false
{
    return R::fieldInfo($query_result, $field_number, false);
}

function ibase_param_info(mixed $query, int $field_number): array|false
{
    return R::fieldInfo($query, $field_number, true);
}

function ibase_affected_rows(mixed $link_identifier = null): int
{
    return R::affectedRows($link_identifier);
}

function ibase_gen_id(string $generator, int $increment = 1, mixed $link_identifier = null): int|false
{
    return R::genId($generator, $increment, $link_identifier);
}

/** ibase_trans([flags], [link]) in any order; one database only */
function ibase_trans(mixed ...$trans_args): mixed
{
    return R::startTrans($trans_args);
}

function ibase_commit(mixed $link_identifier = null): bool
{
    return R::endTrans('commit', $link_identifier);
}

function ibase_rollback(mixed $link_identifier = null): bool
{
    return R::endTrans('rollback', $link_identifier);
}

function ibase_commit_ret(mixed $link_identifier = null): bool
{
    return R::endTrans('commit_ret', $link_identifier);
}

function ibase_rollback_ret(mixed $link_identifier = null): bool
{
    return R::endTrans('rollback_ret', $link_identifier);
}

function ibase_blob_create(mixed $link_identifier = null): mixed
{
    return R::blobCreate($link_identifier);
}

/** ibase_blob_open([link], blob_id) */
function ibase_blob_open(mixed ...$args): mixed
{
    return R::blobOpen($args);
}

function ibase_blob_add(mixed $blob_handle, string $data): void
{
    R::blobAdd($blob_handle, $data);
}

function ibase_blob_get(mixed $blob_handle, int $len): string|false
{
    return R::blobGet($blob_handle, $len);
}

function ibase_blob_close(mixed $blob_handle): string|bool
{
    return R::blobClose($blob_handle, false);
}

function ibase_blob_cancel(mixed $blob_handle): bool
{
    return (bool) R::blobClose($blob_handle, true);
}

/** ibase_blob_info([link], blob_id) */
function ibase_blob_info(mixed ...$args): array|false
{
    return R::blobInfo($args);
}

/** ibase_blob_echo([link], blob_id) */
function ibase_blob_echo(mixed ...$args): bool
{
    return R::blobEcho($args);
}

/** ibase_blob_import([link], file) */
function ibase_blob_import(mixed ...$args): string|false
{
    return R::blobImport($args);
}

function ibase_errmsg(): string|false
{
    return R::errmsg();
}

function ibase_errcode(): int|false
{
    return R::errcode();
}

/** Not implemented: warns and returns false. */
function ibase_name_result(mixed ...$args): bool
{
    return R::notImplemented('ibase_name_result');
}

/** Not implemented: warns and returns false. */
function ibase_query_affected_rows(mixed ...$args): bool
{
    return R::notImplemented('ibase_query_affected_rows');
}

function ibase_add_user(mixed $service_handle, string $user_name, #[\SensitiveParameter] string $password, ?string $first_name = null, ?string $middle_name = null, ?string $last_name = null): bool
{
    return R::user('ibase_add_user', 4, $service_handle, $user_name, $password, $first_name, $middle_name, $last_name);
}

function ibase_modify_user(mixed $service_handle, string $user_name, #[\SensitiveParameter] string $password, ?string $first_name = null, ?string $middle_name = null, ?string $last_name = null): bool
{
    return R::user('ibase_modify_user', 6, $service_handle, $user_name, $password, $first_name, $middle_name, $last_name);
}

function ibase_delete_user(mixed $service_handle, string $user_name): bool
{
    return R::user('ibase_delete_user', 5, $service_handle, $user_name);
}

function ibase_service_attach(?string $host = null, ?string $dba_username = null, #[\SensitiveParameter] ?string $dba_password = null): Service|false
{
    return R::serviceAttach($host, $dba_username, $dba_password);
}

function ibase_service_detach(mixed $service_handle): bool
{
    return R::serviceDetach($service_handle);
}

/** Starts a backup and returns true at once; with $verbose, waits for the end and returns the report. */
function ibase_backup(mixed $service_handle, string $source_db, string $dest_file, int $options = 0, bool $verbose = false): string|bool
{
    return R::backupRestore('ibase_backup', 1, $service_handle, $source_db, $dest_file, $options, $verbose);
}

/** Starts a restore and returns true at once; with $verbose, waits for the end and returns the report. */
function ibase_restore(mixed $service_handle, string $source_file, string $dest_db, int $options = 0, bool $verbose = false): string|bool
{
    return R::backupRestore('ibase_restore', 2, $service_handle, $source_file, $dest_db, $options, $verbose);
}

function ibase_maintain_db(mixed $service_handle, string $db, int $action, int $argument = 0): bool
{
    return R::maintainDb($service_handle, $db, $action, $argument);
}

function ibase_db_info(mixed $service_handle, string $db, int $action, int $argument = 0): string|bool
{
    return R::dbInfo($service_handle, $db, $action, $argument);
}

function ibase_server_info(mixed $service_handle, int $action): string|array|bool
{
    return R::serverInfo($service_handle, $action);
}

/**
 * ibase_wait_event([link,] event1, ...): waits until one of the events is posted (and committed) and returns its name.
 * Posts made before the call are not counted.
 */
function ibase_wait_event(mixed ...$args): string|false
{
    return R::waitEvent($args);
}

/**
 * ibase_set_event_handler([link,] callback, event1, ...): calls callback(name, link) for each posted event; it stops
 * when the callback returns false. Notifications are read when the script calls an ibase_* function (and in
 * ibase_wait_event()), as PHP code cannot run in the background.
 */
function ibase_set_event_handler(mixed ...$args): EventHandler|false
{
    return R::setEventHandler($args);
}

function ibase_free_event_handler(mixed $event): bool
{
    return R::freeEventHandler($event);
}

/** There is no client library: this is the version of firebird-pure. */
function ibase_get_client_version(): int
{
    return (int) explode('.', R::VERSION)[0];
}

/** There is no client library: this is the version of firebird-pure. */
function ibase_get_client_major_version(): int
{
    return (int) explode('.', R::VERSION)[0];
}

/** There is no client library: this is the version of firebird-pure. */
function ibase_get_client_minor_version(): int
{
    return (int) explode('.', R::VERSION)[1];
}

// The fbird_* names are the same functions.

function fbird_connect(?string $database = null, ?string $username = null, ?string $password = null, ?string $charset = null, mixed $buffers = null, mixed $dialect = null, ?string $role = null, mixed $sync = null): mixed
{
    return R::connect('ibase_connect', $database, $username, $password, $charset, $buffers, $dialect, $role);
}

/** Same as ibase_connect(): there are no persistent links in this library. */
function fbird_pconnect(?string $database = null, ?string $username = null, ?string $password = null, ?string $charset = null, mixed $buffers = null, mixed $dialect = null, ?string $role = null, mixed $sync = null): mixed
{
    return R::connect('ibase_pconnect', $database, $username, $password, $charset, $buffers, $dialect, $role);
}

function fbird_close(mixed $link_identifier = null): bool
{
    return R::close($link_identifier);
}

function fbird_drop_db(mixed $link_identifier = null): bool
{
    return R::dropDb($link_identifier);
}

/** ibase_query([link], [transaction], query, ...bind) */
function fbird_query(mixed ...$args): mixed
{
    return R::query($args);
}

/** ibase_prepare([link], [transaction], query) */
function fbird_prepare(mixed ...$args): mixed
{
    return R::prepare($args);
}

function fbird_execute(mixed $query, mixed ...$bind_arg): mixed
{
    return R::execute($query, $bind_arg);
}

function fbird_free_query(mixed $query): bool
{
    return R::freeQuery($query);
}

function fbird_free_result(mixed $result): bool
{
    return R::freeResult($result);
}

function fbird_fetch_row(mixed $result, int $fetch_flags = 0): array|false
{
    return R::fetchRow('ibase_fetch_row', $result, $fetch_flags);
}

function fbird_fetch_assoc(mixed $result, int $fetch_flags = 0): array|false
{
    return R::fetchAssoc('ibase_fetch_assoc', $result, $fetch_flags);
}

function fbird_fetch_object(mixed $result, int $fetch_flags = 0): object|false
{
    $row = R::fetchAssoc('ibase_fetch_object', $result, $fetch_flags);
    return $row === false ? false : (object) $row;
}

function fbird_num_fields(mixed $query_result): int
{
    return R::numFields($query_result);
}

function fbird_num_params(mixed $query): int
{
    return R::numParams($query);
}

function fbird_field_info(mixed $query_result, int $field_number): array|false
{
    return R::fieldInfo($query_result, $field_number, false);
}

function fbird_param_info(mixed $query, int $field_number): array|false
{
    return R::fieldInfo($query, $field_number, true);
}

function fbird_affected_rows(mixed $link_identifier = null): int
{
    return R::affectedRows($link_identifier);
}

function fbird_gen_id(string $generator, int $increment = 1, mixed $link_identifier = null): int|false
{
    return R::genId($generator, $increment, $link_identifier);
}

/** ibase_trans([flags], [link]) in any order; one database only */
function fbird_trans(mixed ...$trans_args): mixed
{
    return R::startTrans($trans_args);
}

function fbird_commit(mixed $link_identifier = null): bool
{
    return R::endTrans('commit', $link_identifier);
}

function fbird_rollback(mixed $link_identifier = null): bool
{
    return R::endTrans('rollback', $link_identifier);
}

function fbird_commit_ret(mixed $link_identifier = null): bool
{
    return R::endTrans('commit_ret', $link_identifier);
}

function fbird_rollback_ret(mixed $link_identifier = null): bool
{
    return R::endTrans('rollback_ret', $link_identifier);
}

function fbird_blob_create(mixed $link_identifier = null): mixed
{
    return R::blobCreate($link_identifier);
}

/** ibase_blob_open([link], blob_id) */
function fbird_blob_open(mixed ...$args): mixed
{
    return R::blobOpen($args);
}

function fbird_blob_add(mixed $blob_handle, string $data): void
{
    R::blobAdd($blob_handle, $data);
}

function fbird_blob_get(mixed $blob_handle, int $len): string|false
{
    return R::blobGet($blob_handle, $len);
}

function fbird_blob_close(mixed $blob_handle): string|bool
{
    return R::blobClose($blob_handle, false);
}

function fbird_blob_cancel(mixed $blob_handle): bool
{
    return (bool) R::blobClose($blob_handle, true);
}

/** ibase_blob_info([link], blob_id) */
function fbird_blob_info(mixed ...$args): array|false
{
    return R::blobInfo($args);
}

/** ibase_blob_echo([link], blob_id) */
function fbird_blob_echo(mixed ...$args): bool
{
    return R::blobEcho($args);
}

/** ibase_blob_import([link], file) */
function fbird_blob_import(mixed ...$args): string|false
{
    return R::blobImport($args);
}

function fbird_errmsg(): string|false
{
    return R::errmsg();
}

function fbird_errcode(): int|false
{
    return R::errcode();
}

/** Not implemented: warns and returns false. */
function fbird_name_result(mixed ...$args): bool
{
    return R::notImplemented('ibase_name_result');
}

/** Not implemented: warns and returns false. */
function fbird_query_affected_rows(mixed ...$args): bool
{
    return R::notImplemented('ibase_query_affected_rows');
}

function fbird_add_user(mixed $service_handle, string $user_name, #[\SensitiveParameter] string $password, ?string $first_name = null, ?string $middle_name = null, ?string $last_name = null): bool
{
    return R::user('ibase_add_user', 4, $service_handle, $user_name, $password, $first_name, $middle_name, $last_name);
}

function fbird_modify_user(mixed $service_handle, string $user_name, #[\SensitiveParameter] string $password, ?string $first_name = null, ?string $middle_name = null, ?string $last_name = null): bool
{
    return R::user('ibase_modify_user', 6, $service_handle, $user_name, $password, $first_name, $middle_name, $last_name);
}

function fbird_delete_user(mixed $service_handle, string $user_name): bool
{
    return R::user('ibase_delete_user', 5, $service_handle, $user_name);
}

function fbird_service_attach(?string $host = null, ?string $dba_username = null, #[\SensitiveParameter] ?string $dba_password = null): Service|false
{
    return R::serviceAttach($host, $dba_username, $dba_password);
}

function fbird_service_detach(mixed $service_handle): bool
{
    return R::serviceDetach($service_handle);
}

/** Starts a backup and returns true at once; with $verbose, waits for the end and returns the report. */
function fbird_backup(mixed $service_handle, string $source_db, string $dest_file, int $options = 0, bool $verbose = false): string|bool
{
    return R::backupRestore('ibase_backup', 1, $service_handle, $source_db, $dest_file, $options, $verbose);
}

/** Starts a restore and returns true at once; with $verbose, waits for the end and returns the report. */
function fbird_restore(mixed $service_handle, string $source_file, string $dest_db, int $options = 0, bool $verbose = false): string|bool
{
    return R::backupRestore('ibase_restore', 2, $service_handle, $source_file, $dest_db, $options, $verbose);
}

function fbird_maintain_db(mixed $service_handle, string $db, int $action, int $argument = 0): bool
{
    return R::maintainDb($service_handle, $db, $action, $argument);
}

function fbird_db_info(mixed $service_handle, string $db, int $action, int $argument = 0): string|bool
{
    return R::dbInfo($service_handle, $db, $action, $argument);
}

function fbird_server_info(mixed $service_handle, int $action): string|array|bool
{
    return R::serverInfo($service_handle, $action);
}

/**
 * ibase_wait_event([link,] event1, ...): waits until one of the events is posted (and committed) and returns its name.
 * Posts made before the call are not counted.
 */
function fbird_wait_event(mixed ...$args): string|false
{
    return R::waitEvent($args);
}

/**
 * ibase_set_event_handler([link,] callback, event1, ...): calls callback(name, link) for each posted event; it stops
 * when the callback returns false. Notifications are read when the script calls an ibase_* function (and in
 * ibase_wait_event()), as PHP code cannot run in the background.
 */
function fbird_set_event_handler(mixed ...$args): EventHandler|false
{
    return R::setEventHandler($args);
}

function fbird_free_event_handler(mixed $event): bool
{
    return R::freeEventHandler($event);
}

/** There is no client library: this is the version of firebird-pure. */
function fbird_get_client_version(): int
{
    return (int) explode('.', R::VERSION)[0];
}

/** There is no client library: this is the version of firebird-pure. */
function fbird_get_client_major_version(): int
{
    return (int) explode('.', R::VERSION)[0];
}

/** There is no client library: this is the version of firebird-pure. */
function fbird_get_client_minor_version(): int
{
    return (int) explode('.', R::VERSION)[1];
}
