<?php

return [

    'objects' => [
        'contact' => 'Contact',
        'company' => 'Company',
        'deal' => 'Deal',
    ],

    'status' => [
        'synced' => 'Synced',
        'queued' => 'Queued',
        'failed' => 'Failed',
        'pending' => 'Not synced',
        'none' => 'Not synced',
    ],

    'activity' => [
        'note' => 'Note',
        'email' => 'Email',
        'call' => 'Call',
        'meeting' => 'Meeting',
        'task' => 'Task',
    ],

    'fields' => [
        'record' => 'Record',
        'object' => 'Object',
        'status' => 'Status',
        'remote_id' => ':crm ID',
        'synced_at' => 'Last synced',
        'attempts' => 'Attempts',
        'updated_at' => 'Updated',
        'property' => 'Property',
        'value' => 'Value',
        'type' => 'Type',
        'activity' => 'Activity',
        'when' => 'When',
    ],

    'actions' => [
        'sync' => 'Sync to :crm',
        'open' => 'Open in :crm',
        'retry' => 'Retry',
        'bulk_heading' => 'Sync the selected records to :crm?',
        'bulk_description' => 'Each record is queued and pushed with its current values. Records without a mapping are skipped.',
    ],

    'notifications' => [
        'synced' => 'Synced to :crm',
        'failed' => 'Sync to :crm failed',
        'queued_one' => 'Queued for :crm',
        'queued_many' => ':count records queued for :crm',
        'synced_many' => ':count records synced to :crm',
        'skipped' => ':count records were skipped (no mapping or not allowed).',
        'bulk_failed' => ':count records failed; see the CRM sync page.',
        'throttled' => 'Too many syncs. Try again in :seconds seconds.',
        'deferred' => ':crm rate limit reached: queued to retry',
    ],

    'result' => [
        'synced' => ':object synced (ID :id).',
        'unchanged' => ':object unchanged.',
        'skipped' => ':object skipped by its condition.',
        'queued' => ':object queued.',
        'deferred' => 'The CRM rate limit was reached; the rest is queued to retry in :seconds seconds.',
        'association_skipped' => 'The :from was not associated with a :to: that record is not synced.',
        'association_failed' => 'Association failed: :message',
    ],

    'widgets' => [
        'record_heading' => 'In :crm',
        'record_empty' => 'Not in :crm yet',
        'record_empty_description' => 'Sync this record to create or update it in the CRM.',
        'activity_heading' => 'Recent :crm activity',
        'activity_empty' => 'No activity yet',
    ],

    'page' => [
        'navigation' => 'CRM sync',
        'title' => ':crm sync',
        'test_connection' => 'Test connection',
        'check_mappings' => 'Check mappings',
        'empty' => 'Nothing synced yet',
        'empty_description' => 'Use the "Sync" action on a mapped resource; every sync is logged here.',
    ],

    'connection' => [
        'configured' => ':crm token set',
        'not_configured' => ':crm token missing (CRM_SYNC_HUBSPOT_TOKEN)',
        'ok' => 'Connected to :crm',
        'failed' => 'Could not connect to :crm',
        'portal' => 'Account :id',
    ],

    'mappings' => [
        'ok' => 'Every mapped property exists',
        'ok_body' => 'Checked :count mapped models.',
        'problems' => ':count mapping problems',
        'failed' => 'Could not read the :crm properties',
        'unknown' => ':model → :object: no property ":property".',
        'read_only' => ':model → :object: ":property" is read-only.',
    ],

    'errors' => [
        'heading' => 'Could not load the CRM data',
        'not_configured' => 'No CRM token is set. Add CRM_SYNC_HUBSPOT_TOKEN (a private-app token) to your .env.',
        'unauthorized' => 'The CRM rejected the token (401). Check CRM_SYNC_HUBSPOT_TOKEN.',
        'forbidden' => 'The private app is missing a scope (403). :message',
        'not_found' => 'The record was not found in the CRM (404).',
        'conflict' => 'The CRM reported a conflict (409), e.g. the email belongs to another contact. :message',
        'api' => 'The CRM returned an error: :message',
        'connection' => 'Could not reach the CRM. Check the network and try again.',
        'rate_limited' => 'The CRM rate limit was reached; retry in :seconds seconds.',
        'unknown_object' => 'This CRM has no ":object" object.',
        'unknown_driver' => 'No CRM driver named ":driver" is registered.',
        'missing_identity' => 'The ":property" value is empty, so the record cannot be matched in the CRM.',
        'gone' => 'The :object was deleted in :crm. Sync again to recreate it.',
        'job_failed' => 'The queued sync failed.',
    ],

];
