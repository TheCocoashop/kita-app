<?php

declare(strict_types=1);

namespace OCA\KitaApp\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;

/**
 * Anlässe: Ausflug, Fest, Elternabend, Arbeitseinsatz … in einer einzigen Funktion.
 * Ein Anlass hat Datum, Ort und Infotext. Dazu schaltet die Orga Bausteine ein:
 *   Rückmeldung (immer): kommt / kommt nicht, Erwachsene, Kinder
 *   Aufgaben:            Eintragen für Aufgaben mit Platzzahl (Aufbau, Kuchen …)
 *   Mitfahren:           „Ich fahre, X Plätze“, „Platz gesucht“, „Wir bringen selbst“, mit Zuordnung
 * Die Art („kind“) liefert nur Voreinstellungen für diese Bausteine.
 *
 * Einstellungen (occ config:app:set kitaapp …):
 *   occasion_mode      off | team | on   (team = nur wer Anlässe anlegen darf sieht das Modul; Standard)
 *   occasion_creators  Gruppen, die Anlässe anlegen dürfen (Standard „Vorstand,Team-Kita“)
 *   occasion_managers  Gruppen, die fremde Anlässe ändern dürfen (Standard „Vorstand“, dazu Admins und die Person, die ihn angelegt hat)
 */
class OccasionService {
	/** Voreinstellungen je Art */
	public const KINDS = [
		'ausflug' => ['label' => 'Ausflug', 'kids' => true, 'tasks' => false, 'rides' => true],
		'fest' => ['label' => 'Fest', 'kids' => true, 'tasks' => true, 'rides' => false],
		'elternabend' => ['label' => 'Elternabend', 'kids' => false, 'tasks' => false, 'rides' => false],
		'arbeit' => ['label' => 'Arbeitseinsatz', 'kids' => false, 'tasks' => true, 'rides' => false],
		'sonstiges' => ['label' => 'Sonstiges', 'kids' => true, 'tasks' => false, 'rides' => false],
	];
	private const TITLE_MAX = 100;
	private const INFO_MAX = 2500;
	private const PLACE_MAX = 120;
	private const NOTE_MAX = 80;
	private const MAX_TASKS = 25;
	private const KEEP_DAYS = 120;

	public function __construct(
		private string $appName,
		private IAppConfig $config,
		private IDBConnection $db,
		private IGroupManager $groups,
		private IUserManager $users,
		private FamilyDirectory $directory,
	) {
	}

	// ---------- Rechte und Schalter ----------

	public function mode(): string {
		$m = $this->config->getValueString($this->appName, 'occasion_mode', 'team');
		return in_array($m, ['off', 'team', 'on'], true) ? $m : 'team';
	}

	private function inGroups(IUser $user, string $key, string $default): bool {
		if ($this->groups->isAdmin($user->getUID())) {
			return true;
		}
		$names = $this->config->getValueString($this->appName, $key, $default);
		foreach (array_filter(array_map('trim', explode(',', $names))) as $g) {
			if ($this->groups->isInGroup($user->getUID(), $g)) {
				return true;
			}
		}
		return false;
	}

	public function canCreate(IUser $user): bool {
		return $this->mode() !== 'off' && $this->inGroups($user, 'occasion_creators', 'Vorstand,Team-Kita');
	}

	private function canEdit(IUser $user, array $occ): bool {
		return $occ['author'] === $user->getUID() || $this->inGroups($user, 'occasion_managers', 'Vorstand');
	}

	public function visibleTo(IUser $user): bool {
		return match ($this->mode()) {
			'on' => true,
			'team' => $this->canCreate($user),
			default => false,
		};
	}

	private function requireVisible(IUser $user): void {
		if (!$this->visibleTo($user)) {
			throw new \RuntimeException('Die Anlässe sind noch nicht freigeschaltet.');
		}
	}

	private function today(): string {
		return (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');
	}

	/** @var array<string,string> */
	private array $names = [];

	private function name(string $uid): string {
		return $this->names[$uid] ??= (($u = $this->users->get($uid)) ? $u->getDisplayName() : 'Ehemaliges Mitglied');
	}

	// ---------- Lesen ----------

	public function state(IUser $user): array {
		if (!$this->visibleTo($user)) {
			return ['enabled' => false];
		}
		$uid = $user->getUID();
		$today = $this->today();
		$from = (new \DateTimeImmutable($today))->modify('-' . self::KEEP_DAYS . ' days')->format('Y-m-d');
		$q = $this->db->getQueryBuilder();
		$rows = $q->select('*')->from('kitaapp_occ')
			->where($q->expr()->gte('day', $q->createNamedParameter($from)))
			->orderBy('day', 'ASC')->addOrderBy('time_from', 'ASC')->executeQuery()->fetchAll();

		$ids = array_map(fn ($r) => (int)$r['id'], $rows);
		$yes = [];
		$mine = [];
		if ($ids) {
			$q = $this->db->getQueryBuilder();
			foreach ($q->select('occ_id', 'uid', 'answer', 'adults', 'kids_n')->from('kitaapp_occ_resp')
				->where($q->expr()->in('occ_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))->executeQuery()->fetchAll() as $r) {
				$o = (int)$r['occ_id'];
				if ($r['answer'] === 'yes') {
					$yes[$o] = ($yes[$o] ?? 0) + 1;
				}
				if ($r['uid'] === $uid) {
					$mine[$o] = $r['answer'];
				}
			}
		}
		$upcoming = [];
		$past = [];
		foreach ($rows as $r) {
			$id = (int)$r['id'];
			$item = $this->summary($r) + ['families' => $yes[$id] ?? 0, 'answer' => $mine[$id] ?? null];
			if ($r['day'] >= $today) {
				$upcoming[] = $item;
			} else {
				array_unshift($past, $item);
			}
		}
		return [
			'enabled' => true,
			'canCreate' => $this->canCreate($user),
			'kinds' => array_map(fn ($k, $v) => ['key' => $k] + $v, array_keys(self::KINDS), self::KINDS),
			'today' => $today,
			'upcoming' => $upcoming,
			'past' => $past,
		];
	}

	private function summary(array $r): array {
		return [
			'id' => (int)$r['id'],
			'title' => $r['title'],
			'kind' => $r['kind'],
			'kindLabel' => self::KINDS[$r['kind']]['label'] ?? 'Anlass',
			'day' => $r['day'],
			'time' => (string)$r['time_from'],
			'place' => (string)$r['place'],
		];
	}

	private function find(int $id): array {
		$q = $this->db->getQueryBuilder();
		$r = $q->select('*')->from('kitaapp_occ')->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeQuery()->fetch();
		if (!$r) {
			throw new \InvalidArgumentException('Diesen Anlass gibt es nicht mehr.');
		}
		return $r;
	}

	private function where(IQueryBuilder $q, int $id, string $col = 'occ_id'): void {
		$q->where($q->expr()->eq($col, $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
	}

	private function rows(string $table, int $id, string $order = 'id'): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from($table);
		$this->where($q, $id);
		return $q->orderBy($order, 'ASC')->executeQuery()->fetchAll();
	}

	public function detail(IUser $user, int $id): array {
		$this->requireVisible($user);
		$occ = $this->find($id);
		$uid = $user->getUID();
		$fam = $this->directory->familyOf($user);
		$withKids = (bool)(int)$occ['with_kids'];

		$resps = [];
		foreach ($this->rows('kitaapp_occ_resp', $id, 'updated') as $r) {
			$resps[$r['uid']] = $r;
		}
		$people = ['families' => 0, 'adults' => 0, 'kids' => 0, 'declined' => 0];
		$responses = [];
		foreach ($resps as $u => $r) {
			if ($r['answer'] === 'no') {
				$people['declined']++;
				continue;
			}
			$people['families']++;
			$people['adults'] += (int)$r['adults'];
			$people['kids'] += (int)$r['kids_n'];
			$responses[] = [
				'uid' => $u,
				'name' => $this->name($u),
				'adults' => (int)$r['adults'],
				'kidsN' => (int)$r['kids_n'],
				'kids' => (string)$r['kids'],
				'note' => (string)$r['note'],
			];
		}
		usort($responses, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

		$out = $this->summary($occ) + [
			'info' => (string)$occ['info'],
			'withKids' => $withKids,
			'useTasks' => (bool)(int)$occ['use_tasks'],
			'useRides' => (bool)(int)$occ['use_rides'],
			'who' => $this->name($occ['author']),
			'canEdit' => $this->canEdit($user, $occ),
			'family' => $fam ? ['children' => array_map(fn ($c) => $c['name'], $fam['children'])] : null,
			'mine' => [
				'resp' => isset($resps[$uid]) ? [
					'answer' => $resps[$uid]['answer'],
					'adults' => (int)$resps[$uid]['adults'],
					'kidsN' => (int)$resps[$uid]['kids_n'],
					'kids' => $resps[$uid]['kids'] === null || $resps[$uid]['kids'] === '' ? [] : explode(', ', $resps[$uid]['kids']),
					'note' => (string)$resps[$uid]['note'],
				] : null,
				'ride' => null,
			],
			'people' => $people,
			'responses' => $responses,
			'tasks' => [],
			'rides' => null,
		];

		if ($out['useTasks']) {
			$claims = [];
			foreach ($this->rows('kitaapp_occ_claim', $id) as $c) {
				$claims[(int)$c['task_id']][] = $c['uid'];
			}
			foreach ($this->rows('kitaapp_occ_task', $id, 'sort') as $t) {
				$ids = $claims[(int)$t['id']] ?? [];
				$out['tasks'][] = [
					'id' => (int)$t['id'],
					'title' => $t['title'],
					'slots' => (int)$t['slots'],
					'taken' => count($ids),
					'mine' => in_array($uid, $ids, true),
					'claimers' => array_map(fn ($u) => ['uid' => $u, 'name' => $this->name($u)], $ids),
				];
			}
		}

		if ($out['useRides']) {
			$rides = [];
			foreach ($this->rows('kitaapp_occ_ride', $id) as $r) {
				$rides[$r['uid']] = $r;
			}
			$kidsOf = fn (string $u) => (int)($resps[$u]['kids_n'] ?? 0);
			$cars = [];
			$needs = [];
			$selfs = [];
			foreach ($rides as $u => $r) {
				if ($r['role'] === 'offer') {
					$cars[$u] = ['uid' => $u, 'name' => $this->name($u), 'seats' => (int)$r['seats'], 'free' => (int)$r['seats'], 'note' => (string)$r['note'], 'passengers' => []];
				}
			}
			foreach ($rides as $u => $r) {
				if ($r['role'] === 'need') {
					$p = ['uid' => $u, 'name' => $this->name($u), 'kidsN' => $kidsOf($u), 'kids' => (string)($resps[$u]['kids'] ?? '')];
					if ($r['with_uid'] !== null && isset($cars[$r['with_uid']])) {
						$cars[$r['with_uid']]['passengers'][] = $p;
						$cars[$r['with_uid']]['free'] -= $p['kidsN'];
					} else {
						$needs[] = $p;
					}
				} elseif ($r['role'] === 'self') {
					$selfs[] = ['uid' => $u, 'name' => $this->name($u), 'kidsN' => $kidsOf($u)];
				}
			}
			$out['rides'] = ['cars' => array_values($cars), 'needs' => $needs, 'selfs' => $selfs];
			if (isset($rides[$uid])) {
				$out['mine']['ride'] = ['role' => $rides[$uid]['role'], 'seats' => (int)$rides[$uid]['seats'], 'with' => $rides[$uid]['with_uid'], 'note' => (string)$rides[$uid]['note']];
			}
		}
		return $out;
	}

	// ---------- Anlegen, ändern, löschen ----------

	private function clean(string $s, int $max, string $what, bool $multiline = false): string {
		$s = trim($multiline ? preg_replace("/[^\P{C}\n]+/u", '', str_replace("\r", '', $s)) : preg_replace('/\s+/u', ' ', $s));
		if (mb_strlen($s) > $max) {
			throw new \InvalidArgumentException("$what ist zu lang (höchstens $max Zeichen).");
		}
		return $s;
	}

	/**
	 * @param array{title:string,kind:string,day:string,time?:string,place?:string,info?:string,withKids?:bool,useTasks?:bool,useRides?:bool,tasks?:array} $d
	 */
	public function save(IUser $user, ?int $id, array $d): int {
		$this->requireVisible($user);
		if (!$this->canCreate($user)) {
			throw new \RuntimeException('Anlässe anlegen dürfen nur Vorstand, Team und die Orga.');
		}
		$occ = null;
		if ($id !== null) {
			$occ = $this->find($id);
			if (!$this->canEdit($user, $occ)) {
				throw new \RuntimeException('Diesen Anlass darf nur die Person ändern, die ihn angelegt hat, oder der Vorstand.');
			}
		}
		$title = $this->clean((string)($d['title'] ?? ''), self::TITLE_MAX, 'Der Titel');
		if (mb_strlen($title) < 3) {
			throw new \InvalidArgumentException('Bitte gib dem Anlass einen Titel.');
		}
		$kind = (string)($d['kind'] ?? 'sonstiges');
		if (!isset(self::KINDS[$kind])) {
			$kind = 'sonstiges';
		}
		$day = (string)($d['day'] ?? '');
		$dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
		if (!$dt || $dt->format('Y-m-d') !== $day) {
			throw new \InvalidArgumentException('Bitte gib das Datum an.');
		}
		$time = trim((string)($d['time'] ?? ''));
		if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
			throw new \InvalidArgumentException('Bitte gib die Uhrzeit so an: 09:30');
		}
		$place = $this->clean((string)($d['place'] ?? ''), self::PLACE_MAX, 'Der Ort');
		$info = $this->clean((string)($d['info'] ?? ''), self::INFO_MAX, 'Der Infotext', true);

		$tasks = [];
		foreach (array_slice((array)($d['tasks'] ?? []), 0, self::MAX_TASKS + 1) as $t) {
			$tt = $this->clean((string)($t['title'] ?? ''), 80, 'Der Name einer Aufgabe');
			if ($tt === '') {
				continue;
			}
			$slots = max(0, min(30, (int)($t['slots'] ?? 0)));
			$tasks[] = ['id' => (int)($t['id'] ?? 0), 'title' => $tt, 'slots' => $slots];
		}
		if (count($tasks) > self::MAX_TASKS) {
			throw new \InvalidArgumentException('Das sind zu viele Aufgaben (höchstens ' . self::MAX_TASKS . ').');
		}
		$useTasks = !empty($d['useTasks']);
		if ($useTasks && !$tasks) {
			throw new \InvalidArgumentException('Bitte trage mindestens eine Aufgabe ein oder schalte „Aufgaben“ aus.');
		}

		$vals = [
			'title' => $title, 'kind' => $kind, 'day' => $day,
			'time_from' => $time === '' ? null : $time,
			'place' => $place === '' ? null : $place,
			'info' => $info === '' ? null : $info,
			'with_kids' => !empty($d['withKids']) ? 1 : 0,
			'use_tasks' => $useTasks ? 1 : 0,
			'use_rides' => !empty($d['useRides']) ? 1 : 0,
		];
		$q = $this->db->getQueryBuilder();
		if ($occ === null) {
			$q->insert('kitaapp_occ');
			foreach ($vals as $k => $v) {
				$q->setValue($k, $q->createNamedParameter($v, is_int($v) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
			}
			$q->setValue('author', $q->createNamedParameter($user->getUID()))
				->setValue('created', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
				->executeStatement();
			$id = (int)$q->getLastInsertId();
		} else {
			$q->update('kitaapp_occ');
			foreach ($vals as $k => $v) {
				$q->set($k, $q->createNamedParameter($v, is_int($v) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
			}
			$this->where($q, $id, 'id');
			$q->executeStatement();
			if (!$vals['with_kids']) {
				// ohne Kinder keine Kinderzahlen, Mitfahren braucht Kinder
				$q = $this->db->getQueryBuilder();
				$q->update('kitaapp_occ_resp')->set('kids_n', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT))->set('kids', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
				$this->where($q, $id);
				$q->executeStatement();
			}
		}
		$this->syncTasks($id, $useTasks ? $tasks : []);
		if (!$vals['use_rides']) {
			$this->deleteWhere('kitaapp_occ_ride', $id);
		}
		return $id;
	}

	/** Aufgaben abgleichen: vorhandene (mit id) ändern, neue anlegen, nicht mehr genannte samt Eintragungen löschen. */
	private function syncTasks(int $occId, array $tasks): void {
		$existing = [];
		foreach ($this->rows('kitaapp_occ_task', $occId) as $t) {
			$existing[(int)$t['id']] = true;
		}
		$keep = [];
		foreach ($tasks as $i => $t) {
			$q = $this->db->getQueryBuilder();
			if ($t['id'] && isset($existing[$t['id']])) {
				$q->update('kitaapp_occ_task')
					->set('title', $q->createNamedParameter($t['title']))
					->set('slots', $q->createNamedParameter($t['slots'], IQueryBuilder::PARAM_INT))
					->set('sort', $q->createNamedParameter($i, IQueryBuilder::PARAM_INT))
					->where($q->expr()->eq('id', $q->createNamedParameter($t['id'], IQueryBuilder::PARAM_INT)))
					->executeStatement();
				$keep[$t['id']] = true;
			} else {
				$q->insert('kitaapp_occ_task')->values([
					'occ_id' => $q->createNamedParameter($occId, IQueryBuilder::PARAM_INT),
					'title' => $q->createNamedParameter($t['title']),
					'slots' => $q->createNamedParameter($t['slots'], IQueryBuilder::PARAM_INT),
					'sort' => $q->createNamedParameter($i, IQueryBuilder::PARAM_INT),
				])->executeStatement();
			}
		}
		foreach (array_keys($existing) as $tid) {
			if (!isset($keep[$tid])) {
				$q = $this->db->getQueryBuilder();
				$q->delete('kitaapp_occ_claim')->where($q->expr()->eq('task_id', $q->createNamedParameter($tid, IQueryBuilder::PARAM_INT)))->executeStatement();
				$q = $this->db->getQueryBuilder();
				$q->delete('kitaapp_occ_task')->where($q->expr()->eq('id', $q->createNamedParameter($tid, IQueryBuilder::PARAM_INT)))->executeStatement();
			}
		}
	}

	private function deleteWhere(string $table, int $id, string $col = 'occ_id'): void {
		$q = $this->db->getQueryBuilder();
		$q->delete($table);
		$this->where($q, $id, $col);
		$q->executeStatement();
	}

	public function delete(IUser $user, int $id): void {
		$this->requireVisible($user);
		$occ = $this->find($id);
		if (!$this->canEdit($user, $occ)) {
			throw new \RuntimeException('Diesen Anlass darf nur die Person löschen, die ihn angelegt hat, oder der Vorstand.');
		}
		foreach (['kitaapp_occ_resp', 'kitaapp_occ_task', 'kitaapp_occ_claim', 'kitaapp_occ_ride'] as $t) {
			$this->deleteWhere($t, $id);
		}
		$this->deleteWhere('kitaapp_occ', $id, 'id');
	}

	// ---------- Rückmeldung ----------

	private function myResp(int $occId, string $uid): ?array {
		$q = $this->db->getQueryBuilder();
		$r = $q->select('*')->from('kitaapp_occ_resp')->where(
			$q->expr()->eq('occ_id', $q->createNamedParameter($occId, IQueryBuilder::PARAM_INT)),
			$q->expr()->eq('uid', $q->createNamedParameter($uid)),
		)->executeQuery()->fetch();
		return $r ?: null;
	}

	private function deleteMine(string $table, int $occId, string $uid): void {
		$q = $this->db->getQueryBuilder();
		$q->delete($table)->where(
			$q->expr()->eq('occ_id', $q->createNamedParameter($occId, IQueryBuilder::PARAM_INT)),
			$q->expr()->eq('uid', $q->createNamedParameter($uid)),
		)->executeStatement();
	}

	/** Mitfahrende, die bei $driver eingetragen waren, wieder auf „Platz gesucht“ setzen. */
	private function releasePassengers(int $occId, string $driver): void {
		$q = $this->db->getQueryBuilder();
		$q->update('kitaapp_occ_ride')->set('with_uid', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))->where(
			$q->expr()->eq('occ_id', $q->createNamedParameter($occId, IQueryBuilder::PARAM_INT)),
			$q->expr()->eq('with_uid', $q->createNamedParameter($driver)),
		)->executeStatement();
	}

	/**
	 * @param string[] $kids Vornamen aus der Familienkarte (nur bei bekannter Familie)
	 */
	public function respond(IUser $user, int $id, string $answer, int $adults, array $kids, int $kidsN, string $note): void {
		$this->requireVisible($user);
		$occ = $this->find($id);
		$uid = $user->getUID();
		if (!in_array($answer, ['yes', 'no'], true)) {
			throw new \InvalidArgumentException('Bitte wählt „Wir kommen“ oder „Wir kommen nicht“.');
		}
		$withKids = (bool)(int)$occ['with_kids'];
		$kidNames = '';
		if ($answer === 'no') {
			$adults = 0;
			$kidsN = 0;
			$note = '';
		} else {
			$adults = max(0, min(10, $adults));
			if ($withKids) {
				$fam = $this->directory->familyOf($user);
				if ($fam) {
					$allowed = array_map(fn ($c) => $c['name'], $fam['children']);
					$kids = array_values(array_unique(array_filter($kids, fn ($k) => in_array($k, $allowed, true))));
					$kidsN = count($kids);
					$kidNames = implode(', ', $kids);
				} else {
					$kidsN = max(0, min(8, $kidsN));
				}
			} else {
				$kidsN = 0;
			}
			if ($adults + $kidsN === 0) {
				throw new \InvalidArgumentException($withKids ? 'Bitte gebt an, wer kommt (Erwachsene oder Kinder).' : 'Bitte gib an, wie viele Erwachsene kommen.');
			}
			$note = $this->clean($note, self::NOTE_MAX, 'Die Anmerkung');
		}
		$vals = [
			'answer' => $answer, 'adults' => $adults, 'kids_n' => $kidsN,
			'kids' => $kidNames === '' ? null : $kidNames, 'note' => $note === '' ? null : $note,
		];
		$existing = $this->myResp($id, $uid);
		$q = $this->db->getQueryBuilder();
		if ($existing) {
			$q->update('kitaapp_occ_resp');
			foreach ($vals as $k => $v) {
				$q->set($k, $q->createNamedParameter($v, is_int($v) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
			}
			$q->set('updated', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))->where($q->expr()->eq('id', $q->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)));
		} else {
			$q->insert('kitaapp_occ_resp')
				->setValue('occ_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT))
				->setValue('uid', $q->createNamedParameter($uid))
				->setValue('updated', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT));
			foreach ($vals as $k => $v) {
				$q->setValue($k, $q->createNamedParameter($v, is_int($v) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
			}
		}
		$q->executeStatement();
		if ($answer === 'no') {
			$this->dropParticipation($id, $uid);
		} elseif ($kidsN === 0) {
			// ohne Kinder kann man keinen Platz suchen
			$ride = $this->myRide($id, $uid);
			if ($ride && $ride['role'] === 'need') {
				$this->deleteMine('kitaapp_occ_ride', $id, $uid);
			}
		}
	}

	/** Absage: Mitfahr-Eintrag und Aufgaben der Familie entfernen. */
	private function dropParticipation(int $id, string $uid): void {
		$ride = $this->myRide($id, $uid);
		if ($ride && $ride['role'] === 'offer') {
			$this->releasePassengers($id, $uid);
		}
		$this->deleteMine('kitaapp_occ_ride', $id, $uid);
		$this->deleteMine('kitaapp_occ_claim', $id, $uid);
	}

	public function withdraw(IUser $user, int $id): void {
		$this->requireVisible($user);
		$this->find($id);
		$uid = $user->getUID();
		$this->dropParticipation($id, $uid);
		$this->deleteMine('kitaapp_occ_resp', $id, $uid);
	}

	// ---------- Aufgaben ----------

	public function claim(IUser $user, int $id, int $taskId): void {
		$this->requireVisible($user);
		$occ = $this->find($id);
		if (!(int)$occ['use_tasks']) {
			throw new \InvalidArgumentException('Bei diesem Anlass gibt es keine Aufgaben.');
		}
		$uid = $user->getUID();
		$q = $this->db->getQueryBuilder();
		$task = $q->select('*')->from('kitaapp_occ_task')->where(
			$q->expr()->eq('id', $q->createNamedParameter($taskId, IQueryBuilder::PARAM_INT)),
			$q->expr()->eq('occ_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
		)->executeQuery()->fetch();
		if (!$task) {
			throw new \InvalidArgumentException('Diese Aufgabe gibt es nicht mehr.');
		}
		$q = $this->db->getQueryBuilder();
		$mine = $q->select('id')->from('kitaapp_occ_claim')->where(
			$q->expr()->eq('task_id', $q->createNamedParameter($taskId, IQueryBuilder::PARAM_INT)),
			$q->expr()->eq('uid', $q->createNamedParameter($uid)),
		)->executeQuery()->fetchOne();
		if ($mine) {
			$q = $this->db->getQueryBuilder();
			$q->delete('kitaapp_occ_claim')->where($q->expr()->eq('id', $q->createNamedParameter((int)$mine, IQueryBuilder::PARAM_INT)))->executeStatement();
			return;
		}
		$q = $this->db->getQueryBuilder();
		$taken = (int)$q->select($q->func()->count('id'))->from('kitaapp_occ_claim')
			->where($q->expr()->eq('task_id', $q->createNamedParameter($taskId, IQueryBuilder::PARAM_INT)))->executeQuery()->fetchOne();
		if ((int)$task['slots'] > 0 && $taken >= (int)$task['slots']) {
			throw new \InvalidArgumentException('Diese Aufgabe ist schon vergeben.');
		}
		$q = $this->db->getQueryBuilder();
		$q->insert('kitaapp_occ_claim')->values([
			'task_id' => $q->createNamedParameter($taskId, IQueryBuilder::PARAM_INT),
			'occ_id' => $q->createNamedParameter($id, IQueryBuilder::PARAM_INT),
			'uid' => $q->createNamedParameter($uid),
		])->executeStatement();
	}

	// ---------- Mitfahren ----------

	private function myRide(int $occId, string $uid): ?array {
		$q = $this->db->getQueryBuilder();
		$r = $q->select('*')->from('kitaapp_occ_ride')->where(
			$q->expr()->eq('occ_id', $q->createNamedParameter($occId, IQueryBuilder::PARAM_INT)),
			$q->expr()->eq('uid', $q->createNamedParameter($uid)),
		)->executeQuery()->fetch();
		return $r ?: null;
	}

	private function requireRides(array $occ): void {
		if (!(int)$occ['use_rides']) {
			throw new \InvalidArgumentException('Bei diesem Anlass gibt es kein Mitfahren.');
		}
	}

	public function ride(IUser $user, int $id, string $role, int $seats, string $note): void {
		$this->requireVisible($user);
		$occ = $this->find($id);
		$this->requireRides($occ);
		$uid = $user->getUID();
		if (!in_array($role, ['offer', 'need', 'self'], true)) {
			throw new \InvalidArgumentException('Bitte wählt eine der Möglichkeiten.');
		}
		$resp = $this->myResp($id, $uid);
		if (!$resp || $resp['answer'] !== 'yes') {
			throw new \InvalidArgumentException('Bitte meldet euch zuerst mit „Wir kommen“ an.');
		}
		if ($role !== 'offer' && (int)$resp['kids_n'] < 1) {
			throw new \InvalidArgumentException('Bitte gebt zuerst bei der Anmeldung an, welche Kinder mitkommen.');
		}
		$seats = $role === 'offer' ? max(1, min(8, $seats)) : 0;
		$note = $this->clean($note, self::NOTE_MAX, 'Die Anmerkung');
		$existing = $this->myRide($id, $uid);
		if ($existing && $existing['role'] === 'offer' && $role !== 'offer') {
			$this->releasePassengers($id, $uid);
		}
		$with = $role === 'need' && $existing && $existing['role'] === 'need' ? $existing['with_uid'] : null;
		$q = $this->db->getQueryBuilder();
		if ($existing) {
			$q->update('kitaapp_occ_ride')
				->set('role', $q->createNamedParameter($role))
				->set('seats', $q->createNamedParameter($seats, IQueryBuilder::PARAM_INT))
				->set('with_uid', $q->createNamedParameter($with, $with === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
				->set('note', $q->createNamedParameter($note === '' ? null : $note, $note === '' ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
				->where($q->expr()->eq('id', $q->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)));
		} else {
			$q->insert('kitaapp_occ_ride')->values([
				'occ_id' => $q->createNamedParameter($id, IQueryBuilder::PARAM_INT),
				'uid' => $q->createNamedParameter($uid),
				'role' => $q->createNamedParameter($role),
				'seats' => $q->createNamedParameter($seats, IQueryBuilder::PARAM_INT),
				'note' => $q->createNamedParameter($note === '' ? null : $note, $note === '' ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
			]);
		}
		$q->executeStatement();
		// Weniger Plätze als Mitfahrende: die zuletzt Eingetragenen wieder freigeben
		if ($role === 'offer') {
			$this->trimPassengers($id, $uid, $seats);
		}
	}

	private function trimPassengers(int $id, string $driver, int $seats): void {
		$q = $this->db->getQueryBuilder();
		$pass = $q->select('uid')->from('kitaapp_occ_ride')->where(
			$q->expr()->eq('occ_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
			$q->expr()->eq('with_uid', $q->createNamedParameter($driver)),
		)->orderBy('id', 'ASC')->executeQuery()->fetchAll(\PDO::FETCH_COLUMN);
		$used = 0;
		foreach ($pass as $p) {
			$n = (int)($this->myResp($id, $p)['kids_n'] ?? 0);
			if ($used + $n > $seats) {
				$q = $this->db->getQueryBuilder();
				$q->update('kitaapp_occ_ride')->set('with_uid', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))->where(
					$q->expr()->eq('occ_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
					$q->expr()->eq('uid', $q->createNamedParameter($p)),
				)->executeStatement();
			} else {
				$used += $n;
			}
		}
	}

	public function rideRemove(IUser $user, int $id): void {
		$this->requireVisible($user);
		$this->requireRides($this->find($id));
		$uid = $user->getUID();
		$ride = $this->myRide($id, $uid);
		if ($ride && $ride['role'] === 'offer') {
			$this->releasePassengers($id, $uid);
		}
		$this->deleteMine('kitaapp_occ_ride', $id, $uid);
	}

	/** Familie $passenger fährt bei $driver mit (leer = wieder „Platz gesucht“). Familien wählen selbst, die Orga kann zuordnen. */
	public function join(IUser $user, int $id, string $passenger, string $driver): void {
		$this->requireVisible($user);
		$occ = $this->find($id);
		$this->requireRides($occ);
		if ($passenger === '') {
			$passenger = $user->getUID();
		}
		if ($passenger !== $user->getUID() && !$this->canEdit($user, $occ)) {
			throw new \RuntimeException('Nur die Orga kann andere Familien zuordnen.');
		}
		$ride = $this->myRide($id, $passenger);
		if (!$ride || $ride['role'] !== 'need') {
			throw new \InvalidArgumentException('Diese Familie sucht keinen Platz.');
		}
		$with = null;
		if ($driver !== '') {
			$car = $this->myRide($id, $driver);
			if (!$car || $car['role'] !== 'offer') {
				throw new \InvalidArgumentException('Dieses Auto gibt es nicht mehr.');
			}
			$need = (int)($this->myResp($id, $passenger)['kids_n'] ?? 0);
			$q = $this->db->getQueryBuilder();
			$others = $q->select('uid')->from('kitaapp_occ_ride')->where(
				$q->expr()->eq('occ_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
				$q->expr()->eq('with_uid', $q->createNamedParameter($driver)),
				$q->expr()->neq('uid', $q->createNamedParameter($passenger)),
			)->executeQuery()->fetchAll(\PDO::FETCH_COLUMN);
			$used = 0;
			foreach ($others as $o) {
				$used += (int)($this->myResp($id, $o)['kids_n'] ?? 0);
			}
			if ($used + $need > (int)$car['seats']) {
				throw new \InvalidArgumentException('In diesem Auto ist nicht mehr genug Platz.');
			}
			$with = $driver;
		}
		$q = $this->db->getQueryBuilder();
		$q->update('kitaapp_occ_ride')->set('with_uid', $q->createNamedParameter($with, $with === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
			->where($q->expr()->eq('id', $q->createNamedParameter((int)$ride['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
	}
}
