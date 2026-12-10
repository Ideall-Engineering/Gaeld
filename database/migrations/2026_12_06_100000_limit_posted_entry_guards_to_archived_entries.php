<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ideall corrects posted entries in place (amend, delete, text edits, project
 * allocations) and keeps each previous state as a revision. Upstream v3.12
 * makes every posted entry immutable in the database, which would block that.
 *
 * The guards stay for archived entries only: once a fiscal year is archived,
 * its entries and lines cannot change, as upstream intends. Posted entries of
 * an open year follow the Ideall rules in the application; a change of their
 * classification or matching key is still written to the audit events.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION gaeld_guard_posted_entry() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.archived_at IS NOT NULL THEN
        IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Posted journal entries cannot be deleted'; END IF;
        IF ROW(NEW.organization_id,NEW.date,NEW.reference,NEW.description,NEW.is_posted) IS DISTINCT FROM ROW(OLD.organization_id,OLD.date,OLD.reference,OLD.description,OLD.is_posted)
           OR NEW.type IS DISTINCT FROM OLD.type
           OR NEW.archived_at IS DISTINCT FROM OLD.archived_at THEN
           RAISE EXCEPTION 'Posted journal entries require a correcting entry';
        END IF;
    END IF;
    -- A posted entry of an open year may change, but a new classification
    -- still leaves an audit event behind.
    IF TG_OP = 'UPDATE' AND OLD.is_posted AND NEW.type IS DISTINCT FROM OLD.type THEN
        INSERT INTO archive_access_events (id,organization_id,actor_id,action,metadata,occurred_at)
        VALUES (gen_random_uuid(), OLD.organization_id, NULLIF(current_setting('gaeld.actor_id', true),'')::bigint,
            'ledger.classification_changed', jsonb_build_object('entry_id',OLD.id,'previous_type',OLD.type,'new_type',NEW.type,'database_role',current_user), CURRENT_TIMESTAMP);
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION gaeld_guard_posted_line() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE parent_posted boolean; parent_archived boolean; parent_organization uuid;
BEGIN
    IF TG_OP IN ('UPDATE', 'DELETE') THEN
        SELECT is_posted, (archived_at IS NOT NULL), organization_id INTO parent_posted, parent_archived, parent_organization FROM journal_entries WHERE id=OLD.journal_entry_id FOR SHARE;
        IF parent_posted OR parent_archived THEN
            IF TG_OP = 'UPDATE' AND (to_jsonb(NEW) - ARRAY['lettrage_key','updated_at']) IS NOT DISTINCT FROM (to_jsonb(OLD) - ARRAY['lettrage_key','updated_at']) THEN
                IF NEW.lettrage_key IS DISTINCT FROM OLD.lettrage_key THEN
                    INSERT INTO archive_access_events (id,organization_id,actor_id,action,metadata,occurred_at)
                    VALUES (gen_random_uuid(), parent_organization, NULLIF(current_setting('gaeld.actor_id', true),'')::bigint,
                        'ledger.matching_changed', jsonb_build_object('line_id',OLD.id,'previous_key',OLD.lettrage_key,'new_key',NEW.lettrage_key,'database_role',current_user), CURRENT_TIMESTAMP);
                END IF;
                RETURN NEW;
            END IF;
            IF parent_archived THEN RAISE EXCEPTION 'Posted journal lines require a correcting entry'; END IF;
        END IF;
    END IF;
    IF TG_OP IN ('INSERT', 'UPDATE') THEN
        SELECT (archived_at IS NOT NULL) INTO parent_archived FROM journal_entries WHERE id=NEW.journal_entry_id FOR SHARE;
        IF parent_archived THEN RAISE EXCEPTION 'Posted journal lines cannot be appended or replaced'; END IF;
        RETURN NEW;
    END IF;
    RETURN OLD;
END;
$$;
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION gaeld_guard_posted_entry() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.is_posted OR OLD.archived_at IS NOT NULL THEN
        IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Posted journal entries cannot be deleted'; END IF;
        IF ROW(NEW.organization_id,NEW.date,NEW.reference,NEW.description,NEW.is_posted) IS DISTINCT FROM ROW(OLD.organization_id,OLD.date,OLD.reference,OLD.description,OLD.is_posted)
           OR ((OLD.type IS NOT NULL OR OLD.archived_at IS NOT NULL) AND NEW.type IS DISTINCT FROM OLD.type)
           OR (OLD.archived_at IS NOT NULL AND NEW.archived_at IS DISTINCT FROM OLD.archived_at) THEN
           RAISE EXCEPTION 'Posted journal entries require a correcting entry';
        END IF;
        IF NEW.type IS DISTINCT FROM OLD.type THEN
            INSERT INTO archive_access_events (id,organization_id,actor_id,action,metadata,occurred_at)
            VALUES (gen_random_uuid(), OLD.organization_id, NULLIF(current_setting('gaeld.actor_id', true),'')::bigint,
                'ledger.classification_changed', jsonb_build_object('entry_id',OLD.id,'previous_type',OLD.type,'new_type',NEW.type,'database_role',current_user), CURRENT_TIMESTAMP);
        END IF;
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION gaeld_guard_posted_line() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE parent_posted boolean; parent_organization uuid;
BEGIN
    IF TG_OP IN ('UPDATE', 'DELETE') THEN
        SELECT (is_posted OR archived_at IS NOT NULL), organization_id INTO parent_posted, parent_organization FROM journal_entries WHERE id=OLD.journal_entry_id FOR SHARE;
        IF parent_posted THEN
            IF TG_OP = 'UPDATE' AND (to_jsonb(NEW) - ARRAY['lettrage_key','updated_at']) IS NOT DISTINCT FROM (to_jsonb(OLD) - ARRAY['lettrage_key','updated_at']) THEN
                IF NEW.lettrage_key IS DISTINCT FROM OLD.lettrage_key THEN
                    INSERT INTO archive_access_events (id,organization_id,actor_id,action,metadata,occurred_at)
                    VALUES (gen_random_uuid(), parent_organization, NULLIF(current_setting('gaeld.actor_id', true),'')::bigint,
                        'ledger.matching_changed', jsonb_build_object('line_id',OLD.id,'previous_key',OLD.lettrage_key,'new_key',NEW.lettrage_key,'database_role',current_user), CURRENT_TIMESTAMP);
                END IF;
                RETURN NEW;
            END IF;
            RAISE EXCEPTION 'Posted journal lines require a correcting entry';
        END IF;
    END IF;
    IF TG_OP IN ('INSERT', 'UPDATE') THEN
        SELECT (is_posted OR archived_at IS NOT NULL) INTO parent_posted FROM journal_entries WHERE id=NEW.journal_entry_id FOR SHARE;
        IF parent_posted THEN RAISE EXCEPTION 'Posted journal lines cannot be appended or replaced'; END IF;
        RETURN NEW;
    END IF;
    RETURN OLD;
END;
$$;
SQL);
    }
};
