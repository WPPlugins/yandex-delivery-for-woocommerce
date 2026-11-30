<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database;

use RuntimeException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\CourierPickup\CourierPickupSchema;

/**
 * Creates the first durable storage schema using WordPress dbDelta.
 */
final class InitialSchema
{
    /** @var \wpdb */
    private $wpdb;

    /** @var TableNames */
    private $tableNames;

    /** @var callable(string): mixed */
    private $dbDelta;

    /** @param callable(string): mixed|null $dbDelta */
    public function __construct(\wpdb $wpdb, TableNames $tableNames, ?callable $dbDelta = null)
    {
        $this->wpdb       = $wpdb;
        $this->tableNames = $tableNames;
        $this->dbDelta    = $dbDelta ?? static function (string $statement) {
            return dbDelta($statement);
        };
    }

    public function install(): void
    {
        foreach ($this->statements() as $statement) {
            ($this->dbDelta)($statement);
            $this->throwOnDatabaseError('create schema');
        }
    }

    /** @return string[] */
    public function statements(): array
    {
        $charsetCollate          = $this->wpdb->get_charset_collate();
        $shipments               = $this->tableNames->shipments();
        $shipmentOffers          = $this->tableNames->shipmentOffers();
        $shipmentEvents          = $this->tableNames->shipmentEvents();
        $shipmentExecutionEvents = $this->tableNames->shipmentExecutionEvents();
        $shipmentInputs          = $this->tableNames->shipmentInputs();
        $shipmentConfirmations   = $this->tableNames->shipmentConfirmations();
        $shipmentStatusPolling   = $this->tableNames->shipmentStatusPolling();
        $shipmentCancellations   = $this->tableNames->shipmentCancellations();
        $documentJobs            = $this->tableNames->documentJobs();
        $placePlans              = $this->tableNames->placePlans();
        $shipmentPlaces          = $this->tableNames->shipmentPlaces();
        $shipmentItems           = $this->tableNames->shipmentPlaceItems();
        $warehouses              = $this->tableNames->warehouses();
        $provisioning            = $this->tableNames->warehouseProvisioning();
        $courierPickups          = $this->tableNames->courierPickups();
        $courierPickupShipments  = $this->tableNames->courierPickupShipments();
        $courierPickupEvents     = $this->tableNames->courierPickupEvents();

        return [
            "CREATE TABLE {$shipments} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				site_id varchar(191) NOT NULL,
				order_id bigint unsigned NOT NULL,
				shipping_item_id bigint unsigned NOT NULL,
				package_key varchar(191) NOT NULL,
				shipping_method_instance_id varchar(191) NOT NULL,
				selected_rate_id varchar(191) NOT NULL,
				warehouse_station_id varchar(191) NULL,
				recovery_evidence longtext NULL,
				state varchar(32) NOT NULL,
				payment_decision varchar(32) NOT NULL,
				quote_fingerprint varchar(191) NOT NULL,
				operator_request_id varchar(191) NULL,
				offer_id varchar(191) NULL,
				request_id varchar(191) NULL,
				tracking_url text NULL,
				logistics_status varchar(191) NULL,
				is_terminal tinyint(1) NOT NULL DEFAULT 0,
				created_at_utc datetime NOT NULL,
				updated_at_utc datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY shipment_key (site_id,order_id,shipping_item_id),
				UNIQUE KEY operator_request (site_id,operator_request_id),
				UNIQUE KEY external_request (site_id,request_id),
				KEY site_updated (site_id,updated_at_utc,id),
				KEY site_state_updated (site_id,state,updated_at_utc,id),
				KEY site_logistics_updated (site_id,logistics_status,updated_at_utc,id),
				KEY active_batch (is_terminal,state,updated_at_utc,id)
			) {$charsetCollate};",
            "CREATE TABLE {$shipmentOffers} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				shipment_id bigint unsigned NOT NULL,
				operator_request_id varchar(191) NOT NULL,
				offer_id varchar(191) NOT NULL,
				raw_price_minor_units bigint unsigned NOT NULL,
				currency char(3) NOT NULL DEFAULT 'RUB',
				created_at_utc datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY shipment_offer (shipment_id,offer_id),
				KEY shipment_created (shipment_id,created_at_utc)
			) {$charsetCollate};",
            "CREATE TABLE {$shipmentEvents} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				shipment_id bigint unsigned NOT NULL,
				event_type varchar(64) NOT NULL,
				from_state varchar(32) NULL,
				to_state varchar(32) NULL,
				logistics_status varchar(191) NULL,
				correlation_id varchar(191) NULL,
				context_json longtext NULL,
				created_at_utc datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY shipment_created (shipment_id,created_at_utc,id)
			) {$charsetCollate};",
            "CREATE TABLE {$shipmentExecutionEvents} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				site_id varchar(64) NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				shipping_item_id bigint(20) unsigned NOT NULL,
				event_sequence int(10) unsigned NOT NULL,
				event_type varchar(64) NOT NULL,
				outcome varchar(16) NOT NULL,
				evidence longtext NOT NULL,
				offer_id varchar(128) NULL,
				request_id varchar(128) NULL,
				tracking_url text NULL,
				logistics_status varchar(128) NULL,
				recorded_at_utc datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY shipment_event_sequence (site_id,order_id,shipping_item_id,event_sequence),
				KEY shipment_timeline (site_id,order_id,shipping_item_id)
			) {$charsetCollate};",
            "CREATE TABLE {$shipmentInputs} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				site_id varchar(64) NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				shipping_item_id bigint(20) unsigned NOT NULL,
				schema_version smallint(5) unsigned NOT NULL,
				operator_request_id varchar(128) NOT NULL,
				payload_json longtext NOT NULL,
				payload_sha256 char(64) NOT NULL,
				row_version bigint(20) unsigned NOT NULL DEFAULT 1,
				created_at_utc datetime NOT NULL,
				updated_at_utc datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY shipment_input (site_id,order_id,shipping_item_id),
				UNIQUE KEY input_operator_request (site_id,operator_request_id)
			) {$charsetCollate};",
            "CREATE TABLE {$shipmentConfirmations} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				site_id varchar(64) NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				shipping_item_id bigint(20) unsigned NOT NULL,
				operator_request_id varchar(128) NOT NULL,
				offer_id varchar(128) NOT NULL,
				state varchar(32) NOT NULL,
				request_id varchar(128) NULL,
				evidence_code varchar(64) NULL,
				account_fingerprint char(64) NULL,
				offer_terms_json text NULL,
				row_version bigint(20) unsigned NOT NULL DEFAULT 1,
				created_at_utc datetime NOT NULL,
				updated_at_utc datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY shipment_confirmation (site_id,order_id,shipping_item_id),
				UNIQUE KEY confirmation_operator_request (site_id,operator_request_id),
				UNIQUE KEY confirmation_provider_request (site_id,request_id)
			) {$charsetCollate};",
            "CREATE TABLE {$shipmentStatusPolling} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				site_id varchar(64) NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				shipping_item_id bigint(20) unsigned NOT NULL,
				tracking varchar(191) NULL,
				tracking_url text NULL,
				status_history_json longtext NOT NULL,
				terminal_outcome varchar(32) NULL,
				terminal tinyint(1) NOT NULL DEFAULT 0,
				retry_count smallint(5) unsigned NOT NULL DEFAULT 0,
				max_retries smallint(5) unsigned NOT NULL,
				retry_at_utc datetime NULL,
				next_poll_at_utc datetime NULL,
				row_version bigint(20) unsigned NOT NULL DEFAULT 1,
				created_at_utc datetime NOT NULL,
				updated_at_utc datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY shipment_polling (site_id,order_id,shipping_item_id),
				KEY retry_due (site_id,terminal,retry_at_utc,id),
				KEY regular_due (site_id,terminal,next_poll_at_utc,id)
			) {$charsetCollate};",
            "CREATE TABLE {$shipmentCancellations} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				site_id varchar(64) NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				shipping_item_id bigint(20) unsigned NOT NULL,
				provider_request_id varchar(128) NOT NULL,
				state varchar(32) NOT NULL,
				attempt_id varchar(128) NOT NULL,
				evidence_code varchar(64) NULL,
				row_version bigint(20) unsigned NOT NULL DEFAULT 1,
				claimed_at_utc datetime NOT NULL,
				updated_at_utc datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY shipment_cancellation (site_id,order_id,shipping_item_id),
				UNIQUE KEY cancellation_attempt (site_id,attempt_id),
				KEY cancellation_provider (site_id,provider_request_id),
				KEY cancellation_state (site_id,state,updated_at_utc,id)
			) {$charsetCollate};",
            "CREATE TABLE {$documentJobs} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				site_id varchar(64) NOT NULL,
				job_id varchar(128) NOT NULL,
				request_type varchar(32) NOT NULL,
				request_json longtext NOT NULL,
				request_sha256 char(64) NOT NULL,
				status varchar(32) NOT NULL,
				attempt smallint(5) unsigned NOT NULL DEFAULT 0,
				max_attempts smallint(5) unsigned NOT NULL,
				claim_token char(64) NULL,
				claimed_at_utc datetime NULL,
				content mediumblob NULL,
				content_sha256 char(64) NULL,
				content_size int(10) unsigned NULL,
				error_code varchar(64) NULL,
				created_at_utc datetime NOT NULL,
				updated_at_utc datetime NOT NULL,
				expires_at_utc datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY document_job (site_id,job_id),
				KEY document_due (site_id,status,updated_at_utc,id),
				KEY document_expiry (site_id,expires_at_utc,id)
			) {$charsetCollate};",
            "CREATE TABLE {$placePlans} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				site_id varchar(64) NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				shipping_item_id bigint(20) unsigned NOT NULL,
				plan_json longtext NOT NULL,
				created_at_utc datetime NOT NULL,
				updated_at_utc datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY shipment_place_plan (site_id,order_id,shipping_item_id)
			) {$charsetCollate};",
            "CREATE TABLE {$shipmentPlaces} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				shipment_id bigint unsigned NOT NULL,
				place_index int unsigned NOT NULL,
				barcode varchar(191) NULL,
				length_mm int unsigned NOT NULL,
				width_mm int unsigned NOT NULL,
				height_mm int unsigned NOT NULL,
				weight_g int unsigned NOT NULL,
				created_at_utc datetime NOT NULL,
				updated_at_utc datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY shipment_place (shipment_id,place_index)
			) {$charsetCollate};",
            "CREATE TABLE {$shipmentItems} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				shipment_id bigint unsigned NOT NULL,
				place_id bigint unsigned NOT NULL,
				order_item_id bigint unsigned NOT NULL,
				quantity bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY place_item (place_id,order_item_id),
				KEY shipment_item (shipment_id,order_item_id)
			) {$charsetCollate};",
            "CREATE TABLE {$warehouses} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				site_id varchar(191) NOT NULL,
				station_id varchar(191) NOT NULL,
				name varchar(255) NOT NULL,
				client_warehouse_id varchar(191) NULL,
				merchant_id varchar(191) NULL,
				active tinyint(1) NOT NULL DEFAULT 1,
				is_default tinyint(1) NOT NULL DEFAULT 0,
				sort_order int NOT NULL DEFAULT 0,
				address_json longtext NULL,
				geo_id varchar(191) NULL,
				latitude decimal(10,7) NULL,
				longitude decimal(10,7) NULL,
				contact_json longtext NULL,
				dropoff_point_id varchar(191) NULL,
				provenance varchar(16) NOT NULL,
				created_at_utc datetime NOT NULL,
				updated_at_utc datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY site_station (site_id,station_id),
				KEY active_sort (site_id,active,sort_order),
				KEY default_warehouse (site_id,is_default)
			) {$charsetCollate};",
            "CREATE TABLE {$provisioning} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				site_id varchar(191) NOT NULL,
				reservation_id char(64) NOT NULL,
				mode varchar(16) NOT NULL,
				operation_key char(64) NOT NULL,
				intent_hash char(64) NOT NULL,
				merchant_id varchar(191) NULL,
				client_warehouse_id varchar(191) NULL,
				station_id varchar(191) NULL,
				phase varchar(32) NOT NULL,
				owner_token char(64) NULL,
				lease_expires_at_utc datetime NULL,
				last_reconciled_at_utc datetime NULL,
				created_at_utc datetime NOT NULL,
				updated_at_utc datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY site_reservation (site_id,reservation_id),
				UNIQUE KEY site_operation (site_id,mode,operation_key),
				KEY phase_lease (site_id,phase,lease_expires_at_utc)
			) {$charsetCollate};",
            CourierPickupSchema::statement($courierPickups, $charsetCollate),
            CourierPickupSchema::shipmentStatement($courierPickupShipments, $charsetCollate),
            CourierPickupSchema::eventStatement($courierPickupEvents, $charsetCollate),
        ];
    }

    private function throwOnDatabaseError(string $operation): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            throw new RuntimeException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Storage exception is never rendered output.
                sprintf('Unable to %1$s: %2$s', $operation, $this->wpdb->last_error),
            );
        }
    }
}
