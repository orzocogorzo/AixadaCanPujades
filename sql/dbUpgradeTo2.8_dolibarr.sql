/*******************************************
 * UPGRADE FILE
 * Dolibarr bridge tables (mapping + sync queue).
 *
 * NOTE: source this file on top of an Aixada 2.8 database.
 */


/**
 * Dolibarr bridge: Aixada entity + id -> Dolibarr id.
 * Checked before creating anything in Dolibarr so a re-run never duplicates.
 * aixada_id is a string to allow composite ids, e.g. '<order_id>-<uf_id>'.
 **/
create table if not exists aixada_dolibarr_map (
  entity        varchar(40)   not null, -- 'provider', 'uf', 'supplierorder', 'order', ...
  aixada_id     varchar(64)   not null,
  dolibarr_id   int           not null,
  ts            timestamp     default current_timestamp on update current_timestamp,
  primary key (entity, aixada_id),
  key (entity, dolibarr_id)
) engine=InnoDB default character set utf8 collate utf8_general_ci;

/**
 * Dolibarr bridge: pending / failed syncs, retried by php/bridges/dolibarr/retry.php
 **/
create table if not exists aixada_dolibarr_queue (
  id            int           not null auto_increment,
  module        varchar(40)   not null, -- 'orders', 'members', ...
  oper          varchar(40)   not null, -- 'sync', 'remove', ...
  aixada_id     int           not null,
  status        varchar(10)   not null default 'pending', -- pending|done|failed|cancelled
  attempts      int           not null default 0,
  last_error    text          default null,
  ts_created    timestamp     default current_timestamp,
  ts_updated    timestamp     null default null,
  primary key (id),
  key (module, status),
  key (module, aixada_id)
) engine=InnoDB default character set utf8 collate utf8_general_ci;

insert into aixada_version (module_name, version) values ('dolibarr_bridge', '1');
