<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\CourierPickup;

use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;

/** DDL owned by the courier-pickup lifecycle repository. */
final class CourierPickupSchema
{
    public static function statement(string $table, string $charsetCollate): string
    {
        $table = TableNames::validatedIdentifier($table);

        return sprintf(
            'CREATE TABLE %s (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				site_id varchar(191) NOT NULL,
				station_id varchar(191) NOT NULL,
				operator_request_id varchar(191) NOT NULL,
				provider_pickup_id varchar(191) NULL,
				state varchar(32) NOT NULL,
				request_json longtext NOT NULL,
				composition_json longtext NULL,
				composition_sha256 char(64) NULL,
				shipment_count smallint unsigned NULL,
				total_weight_g bigint unsigned NULL,
				total_volume_mm3 bigint unsigned NULL,
				active_station_id varchar(191) NULL,
				row_version bigint unsigned NOT NULL DEFAULT 1,
				created_at_utc datetime NOT NULL,
				updated_at_utc datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY site_operator_request (site_id,operator_request_id),
				UNIQUE KEY site_active_station (site_id,active_station_id),
				KEY site_station_latest (site_id,station_id,created_at_utc,id),
				KEY active_pickup (site_id,state,updated_at_utc)
			) %s',
            $table,
            $charsetCollate,
        );
    }

    public static function shipmentStatement(string $table, string $charsetCollate): string
    {
        $table = TableNames::validatedIdentifier($table);

        return sprintf(
            'CREATE TABLE %s (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				pickup_id bigint unsigned NOT NULL,
				site_id varchar(191) NOT NULL,
				operator_request_id varchar(191) NOT NULL,
				shipment_id bigint unsigned NOT NULL,
				order_id bigint unsigned NOT NULL,
				shipping_item_id bigint unsigned NOT NULL,
				station_id varchar(191) NOT NULL,
				member_json longtext NOT NULL,
				member_sha256 char(64) NOT NULL,
				total_weight_g bigint unsigned NOT NULL,
				total_volume_mm3 bigint unsigned NOT NULL,
				active_shipment_id bigint unsigned NULL,
				created_at_utc datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY pickup_shipment (pickup_id,shipment_id),
				UNIQUE KEY site_active_shipment (site_id,active_shipment_id),
				KEY site_order_shipping (site_id,order_id,shipping_item_id),
				KEY site_operator (site_id,operator_request_id,id)
			) %s',
            $table,
            $charsetCollate,
        );
    }

    public static function eventStatement(string $table, string $charsetCollate): string
    {
        $table = TableNames::validatedIdentifier($table);

        return sprintf(
            'CREATE TABLE %s (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				pickup_id bigint unsigned NOT NULL,
				site_id varchar(191) NOT NULL,
				operator_request_id varchar(191) NOT NULL,
				event_sequence smallint unsigned NOT NULL,
				state varchar(32) NOT NULL,
				created_at_utc datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY pickup_sequence (pickup_id,event_sequence),
				KEY site_operator_created (site_id,operator_request_id,created_at_utc,id)
			) %s',
            $table,
            $charsetCollate,
        );
    }
}
