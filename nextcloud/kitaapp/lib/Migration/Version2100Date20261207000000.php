<?php

declare(strict_types=1);

namespace OCA\KitaApp\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Anlässe (Ausflug, Fest, Elternabend …): Anlass, Rückmeldungen, Aufgaben, Mitfahren. */
class Version2100Date20261207000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if (!$schema->hasTable('kitaapp_occ')) {
			$t = $schema->createTable('kitaapp_occ');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 100]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'sonstiges']);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('time_from', Types::STRING, ['notnull' => false, 'length' => 5]);
			$t->addColumn('place', Types::STRING, ['notnull' => false, 'length' => 120]);
			$t->addColumn('info', Types::TEXT, ['notnull' => false]);
			$t->addColumn('with_kids', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('use_tasks', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('use_rides', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('author', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created', Types::BIGINT, ['notnull' => true, 'length' => 8]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['day'], 'kita_occ_day');
			$changed = true;
		}

		// Rückmeldung einer Familie: kommt / kommt nicht, mit Zahl der Erwachsenen und Kinder
		if (!$schema->hasTable('kitaapp_occ_resp')) {
			$t = $schema->createTable('kitaapp_occ_resp');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
			$t->addColumn('occ_id', Types::BIGINT, ['notnull' => true, 'length' => 8]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('answer', Types::STRING, ['notnull' => true, 'length' => 4, 'default' => 'yes']);
			$t->addColumn('adults', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('kids_n', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('kids', Types::STRING, ['notnull' => false, 'length' => 200]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 80]);
			$t->addColumn('updated', Types::BIGINT, ['notnull' => true, 'length' => 8]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['occ_id', 'uid'], 'kita_occ_resp_u');
			$changed = true;
		}

		if (!$schema->hasTable('kitaapp_occ_task')) {
			$t = $schema->createTable('kitaapp_occ_task');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
			$t->addColumn('occ_id', Types::BIGINT, ['notnull' => true, 'length' => 8]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 80]);
			$t->addColumn('slots', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('sort', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['occ_id'], 'kita_occ_task_occ');
			$changed = true;
		}

		if (!$schema->hasTable('kitaapp_occ_claim')) {
			$t = $schema->createTable('kitaapp_occ_claim');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
			$t->addColumn('task_id', Types::BIGINT, ['notnull' => true, 'length' => 8]);
			$t->addColumn('occ_id', Types::BIGINT, ['notnull' => true, 'length' => 8]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['task_id', 'uid'], 'kita_occ_claim_u');
			$t->addIndex(['occ_id'], 'kita_occ_claim_occ');
			$changed = true;
		}

		// Mitfahren: role = offer (ich fahre), need (Platz gesucht), self (wir bringen und holen selbst)
		if (!$schema->hasTable('kitaapp_occ_ride')) {
			$t = $schema->createTable('kitaapp_occ_ride');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
			$t->addColumn('occ_id', Types::BIGINT, ['notnull' => true, 'length' => 8]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('role', Types::STRING, ['notnull' => true, 'length' => 6]);
			$t->addColumn('seats', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('with_uid', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 80]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['occ_id', 'uid'], 'kita_occ_ride_u');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
