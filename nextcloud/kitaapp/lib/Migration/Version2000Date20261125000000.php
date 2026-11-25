<?php

declare(strict_types=1);

namespace OCA\KitaApp\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Ideen-Board: Ideen, anonyme Stimmen und Kommentare. */
class Version2000Date20261125000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if (!$schema->hasTable('kitaapp_idea')) {
			$t = $schema->createTable('kitaapp_idea');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 120]);
			$t->addColumn('body', Types::TEXT, ['notnull' => false]);
			$t->addColumn('author', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created', Types::BIGINT, ['notnull' => true, 'length' => 8]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 12, 'default' => 'new']);
			$t->addColumn('status_note', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('status_at', Types::BIGINT, ['notnull' => false, 'length' => 8]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['status'], 'kita_idea_status');
			$changed = true;
		}

		// Stimmen: die App speichert, wer abgestimmt hat (damit niemand doppelt zählt), zeigt aber nie Namen.
		if (!$schema->hasTable('kitaapp_idea_vote')) {
			$t = $schema->createTable('kitaapp_idea_vote');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
			$t->addColumn('idea_id', Types::BIGINT, ['notnull' => true, 'length' => 8]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['idea_id', 'uid'], 'kita_idea_vote_u');
			$t->addIndex(['uid'], 'kita_idea_vote_uid');
			$changed = true;
		}

		if (!$schema->hasTable('kitaapp_idea_comment')) {
			$t = $schema->createTable('kitaapp_idea_comment');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
			$t->addColumn('idea_id', Types::BIGINT, ['notnull' => true, 'length' => 8]);
			$t->addColumn('author', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created', Types::BIGINT, ['notnull' => true, 'length' => 8]);
			$t->addColumn('body', Types::STRING, ['notnull' => true, 'length' => 600]);
			$t->addColumn('reported', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('deleted', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['idea_id'], 'kita_idea_com_idea');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
