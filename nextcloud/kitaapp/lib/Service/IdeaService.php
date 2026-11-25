<?php

declare(strict_types=1);

namespace OCA\KitaApp\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/**
 * Ideen-Board: Alle können Ideen einreichen, abstimmen und kommentieren. Der Status wird gepflegt.
 * Stimmen sind anonym (die App speichert, wer abgestimmt hat, gibt es aber nie aus). Kommentare und Ideen tragen Namen.
 *
 * Einstellungen (occ config:app:set kitaapp …):
 *   ideas_mode        off | team | on   (team = nur Team, Vorstand und Admins sehen das Board; Standard)
 *   ideas_moderators  Gruppen, die Kommentare löschen und gemeldete sehen (Standard „Vorstand,Team-Kita“)
 *   ideas_managers    Gruppen, die den Status setzen dürfen (Standard leer, dann nur Nextcloud-Admins)
 *   ideas_mail        Adresse für eine Mail bei neuer Idee (leer = keine Mail)
 */
class IdeaService {
	public const STATUS = [
		'new' => 'Neu',
		'checking' => 'Wird geprüft',
		'planned' => 'Geplant',
		'doing' => 'In Arbeit',
		'done' => 'Umgesetzt',
		'declined' => 'Abgelehnt',
	];
	/** Auf diese Ideen kann man noch abstimmen und kommentieren. */
	private const OPEN = ['new', 'checking', 'planned', 'doing'];
	public const MAX_VOTES = 3;
	private const TITLE_MAX = 100;
	private const BODY_MAX = 1000;
	private const COMMENT_MAX = 500;

	public function __construct(
		private string $appName,
		private IAppConfig $config,
		private IDBConnection $db,
		private IGroupManager $groups,
		private IUserManager $users,
		private IMailer $mailer,
		private LoggerInterface $logger,
		private OrgSettings $org,
	) {
	}

	// ---------- Rechte und Schalter ----------

	public function mode(): string {
		$m = $this->config->getValueString($this->appName, 'ideas_mode', 'team');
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

	public function canModerate(IUser $user): bool {
		return $this->inGroups($user, 'ideas_moderators', 'Vorstand,Team-Kita');
	}

	public function canManage(IUser $user): bool {
		return $this->inGroups($user, 'ideas_managers', '');
	}

	public function visibleTo(IUser $user): bool {
		return match ($this->mode()) {
			'on' => true,
			'team' => $this->canModerate($user),
			default => false,
		};
	}

	private function requireVisible(IUser $user): void {
		if (!$this->visibleTo($user)) {
			throw new \RuntimeException('Das Ideen-Board ist noch nicht freigeschaltet.');
		}
	}

	private function name(string $uid): string {
		$u = $this->users->get($uid);
		return $u ? $u->getDisplayName() : 'Ehemaliges Mitglied';
	}


	// ---------- Lesen ----------

	public function state(IUser $user): array {
		if (!$this->visibleTo($user)) {
			return ['enabled' => false];
		}
		$uid = $user->getUID();
		$qb = $this->db->getQueryBuilder();
		$rows = $qb->select('*')->from('kitaapp_idea')->orderBy('id', 'DESC')->executeQuery()->fetchAll();

		$votes = [];
		foreach ($this->db->getQueryBuilder()->select('idea_id')->selectAlias($qb->func()->count('id'), 'n')->from('kitaapp_idea_vote')->groupBy('idea_id')->executeQuery()->fetchAll() as $r) {
			$votes[(int)$r['idea_id']] = (int)$r['n'];
		}
		$mine = [];
		$q = $this->db->getQueryBuilder();
		foreach ($q->select('idea_id')->from('kitaapp_idea_vote')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeQuery()->fetchAll() as $r) {
			$mine[(int)$r['idea_id']] = true;
		}
		$comments = [];
		$q = $this->db->getQueryBuilder();
		foreach ($q->select('idea_id')->selectAlias($q->func()->count('id'), 'n')->from('kitaapp_idea_comment')
			->where($q->expr()->eq('deleted', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))->groupBy('idea_id')->executeQuery()->fetchAll() as $r) {
			$comments[(int)$r['idea_id']] = (int)$r['n'];
		}

		$ideas = [];
		$used = 0;
		foreach ($rows as $r) {
			$id = (int)$r['id'];
			$open = in_array($r['status'], self::OPEN, true);
			if ($open && isset($mine[$id])) {
				$used++;
			}
			$ideas[] = $this->shape($r, $votes[$id] ?? 0, isset($mine[$id]), $comments[$id] ?? 0, $uid);
		}
		return [
			'enabled' => true,
			'canManage' => $this->canManage($user),
			'canModerate' => $this->canModerate($user),
			'statuses' => self::STATUS,
			'maxVotes' => self::MAX_VOTES,
			'votesLeft' => max(0, self::MAX_VOTES - $used),
			'ideas' => $ideas,
		];
	}

	private function shape(array $r, int $votes, bool $voted, int $comments, string $uid): array {
		return [
			'id' => (int)$r['id'],
			'title' => $r['title'],
			'body' => (string)$r['body'],
			'who' => $this->name($r['author']),
			'mine' => $r['author'] === $uid,
			'created' => (int)$r['created'],
			'status' => $r['status'],
			'statusLabel' => self::STATUS[$r['status']] ?? $r['status'],
			'note' => (string)$r['status_note'],
			'statusAt' => $r['status_at'] === null ? null : (int)$r['status_at'],
			'open' => in_array($r['status'], self::OPEN, true),
			'votes' => $votes,
			'voted' => $voted,
			'comments' => $comments,
		];
	}

	private function find(int $id): array {
		$q = $this->db->getQueryBuilder();
		$r = $q->select('*')->from('kitaapp_idea')->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeQuery()->fetch();
		if (!$r) {
			throw new \InvalidArgumentException('Diese Idee gibt es nicht mehr.');
		}
		return $r;
	}

	public function detail(IUser $user, int $id): array {
		$this->requireVisible($user);
		$r = $this->find($id);
		$uid = $user->getUID();
		$mod = $this->canModerate($user);
		$q = $this->db->getQueryBuilder();
		$votes = (int)$q->select($q->func()->count('id'))->from('kitaapp_idea_vote')->where($q->expr()->eq('idea_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeQuery()->fetchOne();
		$q = $this->db->getQueryBuilder();
		$voted = (bool)$q->select('id')->from('kitaapp_idea_vote')->where($q->expr()->eq('idea_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)), $q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeQuery()->fetchOne();
		$q = $this->db->getQueryBuilder();
		$cs = $q->select('*')->from('kitaapp_idea_comment')->where(
			$q->expr()->eq('idea_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
			$q->expr()->eq('deleted', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
		)->orderBy('id', 'ASC')->executeQuery()->fetchAll();
		$idea = $this->shape($r, $votes, $voted, count($cs), $uid);
		$idea['comments'] = array_map(fn ($c) => [
			'id' => (int)$c['id'],
			'who' => $this->name($c['author']),
			'mine' => $c['author'] === $uid,
			'created' => (int)$c['created'],
			'body' => $c['body'],
			'reported' => $mod && (int)$c['reported'] === 1,
		], $cs);
		return $idea;
	}

	// ---------- Schreiben ----------

	private function clean(string $s, int $max, string $what): string {
		$s = trim(str_replace("\r\n", "\n", strip_tags($s)));
		if (mb_strlen($s) > $max) {
			throw new \InvalidArgumentException("$what ist zu lang (höchstens $max Zeichen).");
		}
		return $s;
	}

	public function create(IUser $user, string $title, string $body): int {
		$this->requireVisible($user);
		$title = trim(preg_replace('/\s+/u', ' ', $this->clean($title, self::TITLE_MAX, 'Der Titel')));
		$body = $this->clean($body, self::BODY_MAX, 'Die Beschreibung');
		if (mb_strlen($title) < 4) {
			throw new \InvalidArgumentException('Bitte gib der Idee einen kurzen Titel.');
		}
		// Gegen Doppeltippen und Spam: höchstens fünf eigene Ideen pro Tag
		$q = $this->db->getQueryBuilder();
		$today = (int)$q->select($q->func()->count('id'))->from('kitaapp_idea')->where(
			$q->expr()->eq('author', $q->createNamedParameter($user->getUID())),
			$q->expr()->gt('created', $q->createNamedParameter(time() - 86400, IQueryBuilder::PARAM_INT)),
		)->executeQuery()->fetchOne();
		if ($today >= 5) {
			throw new \InvalidArgumentException('Das waren heute schon viele Ideen. Bitte morgen weiter.');
		}
		$q = $this->db->getQueryBuilder();
		$q->insert('kitaapp_idea')->values([
			'title' => $q->createNamedParameter($title),
			'body' => $q->createNamedParameter($body === '' ? null : $body),
			'author' => $q->createNamedParameter($user->getUID()),
			'created' => $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			'status' => $q->createNamedParameter('new'),
		])->executeStatement();
		$id = (int)$q->getLastInsertId();
		$this->mailNew($user, $title, $body);
		return $id;
	}

	public function vote(IUser $user, int $id): void {
		$this->requireVisible($user);
		$r = $this->find($id);
		$uid = $user->getUID();
		$q = $this->db->getQueryBuilder();
		$had = $q->select('id')->from('kitaapp_idea_vote')->where($q->expr()->eq('idea_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)), $q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeQuery()->fetchOne();
		if ($had !== false) {
			$q = $this->db->getQueryBuilder();
			$q->delete('kitaapp_idea_vote')->where($q->expr()->eq('id', $q->createNamedParameter((int)$had, IQueryBuilder::PARAM_INT)))->executeStatement();
			return;
		}
		if (!in_array($r['status'], self::OPEN, true)) {
			throw new \InvalidArgumentException('Bei dieser Idee kann man nicht mehr abstimmen.');
		}
		$q = $this->db->getQueryBuilder();
		$used = (int)$q->select($q->func()->count('v.id'))->from('kitaapp_idea_vote', 'v')
			->innerJoin('v', 'kitaapp_idea', 'i', $q->expr()->eq('i.id', 'v.idea_id'))
			->where($q->expr()->eq('v.uid', $q->createNamedParameter($uid)), $q->expr()->in('i.status', $q->createNamedParameter(self::OPEN, IQueryBuilder::PARAM_STR_ARRAY)))
			->executeQuery()->fetchOne();
		if ($used >= self::MAX_VOTES) {
			throw new \InvalidArgumentException('Du hast alle ' . self::MAX_VOTES . ' Stimmen vergeben. Nimm bei einer anderen Idee deine Stimme zurück, dann kannst du hier abstimmen.');
		}
		$q = $this->db->getQueryBuilder();
		try {
			$q->insert('kitaapp_idea_vote')->values([
				'idea_id' => $q->createNamedParameter($id, IQueryBuilder::PARAM_INT),
				'uid' => $q->createNamedParameter($uid),
			])->executeStatement();
		} catch (\Throwable $e) {
			// doppelt getippt: schon gezählt
		}
	}

	public function comment(IUser $user, int $id, string $body): void {
		$this->requireVisible($user);
		$r = $this->find($id);
		if (!in_array($r['status'], self::OPEN, true)) {
			throw new \InvalidArgumentException('Diese Idee ist abgeschlossen. Neue Gedanken dazu gern als neue Idee.');
		}
		$body = trim($this->clean($body, self::COMMENT_MAX, 'Der Kommentar'));
		if ($body === '') {
			throw new \InvalidArgumentException('Bitte schreib etwas.');
		}
		$q = $this->db->getQueryBuilder();
		$q->insert('kitaapp_idea_comment')->values([
			'idea_id' => $q->createNamedParameter($id, IQueryBuilder::PARAM_INT),
			'author' => $q->createNamedParameter($user->getUID()),
			'created' => $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			'body' => $q->createNamedParameter($body),
		])->executeStatement();
	}

	private function findComment(int $cid): array {
		$q = $this->db->getQueryBuilder();
		$r = $q->select('*')->from('kitaapp_idea_comment')->where($q->expr()->eq('id', $q->createNamedParameter($cid, IQueryBuilder::PARAM_INT)), $q->expr()->eq('deleted', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))->executeQuery()->fetch();
		if (!$r) {
			throw new \InvalidArgumentException('Diesen Kommentar gibt es nicht mehr.');
		}
		return $r;
	}

	public function reportComment(IUser $user, int $cid): void {
		$this->requireVisible($user);
		$this->findComment($cid);
		$q = $this->db->getQueryBuilder();
		$q->update('kitaapp_idea_comment')->set('reported', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('id', $q->createNamedParameter($cid, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	public function deleteComment(IUser $user, int $cid): void {
		$this->requireVisible($user);
		$c = $this->findComment($cid);
		if ($c['author'] !== $user->getUID() && !$this->canModerate($user)) {
			throw new \InvalidArgumentException('Das darfst du nicht löschen.');
		}
		$q = $this->db->getQueryBuilder();
		$q->update('kitaapp_idea_comment')->set('deleted', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('id', $q->createNamedParameter($cid, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	public function setStatus(IUser $user, int $id, string $status, string $note): void {
		$this->requireVisible($user);
		if (!$this->canManage($user)) {
			throw new \RuntimeException('Den Status setzt nur die Administration.');
		}
		if (!isset(self::STATUS[$status])) {
			throw new \InvalidArgumentException('Unbekannter Status.');
		}
		$note = trim(preg_replace('/\s+/u', ' ', strip_tags($note)));
		if (mb_strlen($note) > 255) {
			throw new \InvalidArgumentException('Die Begründung ist zu lang.');
		}
		if ($status === 'declined' && $note === '') {
			throw new \InvalidArgumentException('Bitte schreibe bei „Abgelehnt“ kurz dazu, warum.');
		}
		$this->find($id);
		$q = $this->db->getQueryBuilder();
		$q->update('kitaapp_idea')
			->set('status', $q->createNamedParameter($status))
			->set('status_note', $q->createNamedParameter($note === '' ? null : $note))
			->set('status_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	public function delete(IUser $user, int $id): void {
		$this->requireVisible($user);
		$r = $this->find($id);
		$own = $r['author'] === $user->getUID() && $r['status'] === 'new';
		if (!$own && !$this->canManage($user)) {
			throw new \InvalidArgumentException('Das darfst du nicht löschen.');
		}
		foreach (['kitaapp_idea_vote', 'kitaapp_idea_comment'] as $t) {
			$q = $this->db->getQueryBuilder();
			$q->delete($t)->where($q->expr()->eq('idea_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		}
		$q = $this->db->getQueryBuilder();
		$q->delete('kitaapp_idea')->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** Optional: Mail an die Administration bei einer neuen Idee. */
	private function mailNew(IUser $user, string $title, string $body): void {
		$addr = trim($this->config->getValueString($this->appName, 'ideas_mail', ''));
		if ($addr === '') {
			return;
		}
		try {
			$msg = $this->mailer->createMessage();
			$msg->setTo([$addr => 'Ideen']);
			$msg->setSubject('Neue Idee: ' . $title);
			$msg->setPlainBody("Neue Idee in der KiTa-App von {$user->getDisplayName()}:\n\n{$title}\n\n{$body}\n\nIm Ideen-Board in der App ansehen und den Status setzen.\n\n" . $this->org->name() . "\n");
			$this->mailer->send($msg);
		} catch (\Throwable $e) {
			$this->logger->warning('Ideen-Mail nicht gesendet: ' . $e->getMessage(), ['app' => $this->appName]);
		}
	}
}
