<?php

declare(strict_types=1);

namespace OCA\KitaApp\Service;

use OCA\DAV\CalDAV\CalDavBackend;
use OCP\IAppConfig;
use Sabre\VObject\Reader;

/**
 * „Wald belegt“: Wer am Wochenende putzt, braucht den Wald für sich. Diese Prüfung vergleicht eine neue Zeit mit
 * den Waldnutzungs-Terminen und den Putzzeiten anderer Familien. So können Eltern sie in den Kalender eintragen,
 * ohne dass jemand den Wald doppelt belegt. Sie liest die Kalender mit den Rechten der App, damit auch Eltern
 * prüfen können, die den Waldnutzungs-Kalender selbst nicht sehen.
 *
 * Einstellungen (occ config:app:set kitaapp …):
 *   forest_calendars       IDs der Kalender „Waldnutzung“ (Standard 28); jeder Termin dort belegt den Wald
 *   forest_putz_calendars  IDs der Kalender, in denen Eltern ihre Putzzeit eintragen (Standard 11, Elternkalender)
 *                          Termine, deren Titel mit „Putzdienst“ beginnt, belegen den Wald
 */
class ForestService {
	private const TZ = 'Europe/Berlin';

	public function __construct(
		private string $appName,
		private IAppConfig $config,
		private CalDavBackend $calendars,
	) {
	}

	/** @return int[] */
	private function ids(string $key, string $default): array {
		$raw = $this->config->getValueString($this->appName, $key, $default);
		return array_values(array_filter(array_map('intval', preg_split('/[,\s]+/', $raw) ?: [])));
	}

	/**
	 * @return list<array{title:string,calendar:string,start:string,end:string}> Termine, die sich überschneiden
	 */
	public function conflicts(\DateTimeImmutable $from, \DateTimeImmutable $to, string $excludeUid = ''): array {
		if ($to <= $from) {
			throw new \InvalidArgumentException('Das Ende muss nach dem Beginn liegen.');
		}
		$out = [];
		$jobs = [];
		foreach ($this->ids('forest_calendars', '28') as $id) {
			$jobs[$id] = false;
		}
		foreach ($this->ids('forest_putz_calendars', '11') as $id) {
			$jobs[$id] = $jobs[$id] ?? true; // true = nur Termine „Putzdienst …“
		}
		foreach ($jobs as $calendarId => $onlyPutz) {
			$info = $this->calendars->getCalendarById($calendarId);
			$calName = (string)($info['{DAV:}displayname'] ?? '');
			foreach ($this->calendars->getCalendarObjects($calendarId) as $row) {
				$obj = $this->calendars->getCalendarObject($calendarId, $row['uri']);
				if (!$obj) {
					continue;
				}
				try {
					$cal = Reader::read($obj['calendardata']);
					$cal = $cal->expand($from->setTimezone(new \DateTimeZone('UTC')), $to->setTimezone(new \DateTimeZone('UTC')));
				} catch (\Throwable $e) {
					continue;
				}
				foreach ($cal->VEVENT ?? [] as $ev) {
					if (!isset($ev->DTSTART)) {
						continue;
					}
					$title = trim((string)$ev->SUMMARY);
					if ($onlyPutz && !preg_match('/^Putzdienst/iu', $title)) {
						continue;
					}
					if ($excludeUid !== '' && (string)$ev->UID === $excludeUid) {
						continue;
					}
					[$s, $e] = $this->span($ev);
					if ($s < $to && $from < $e) {
						$out[] = ['title' => $title, 'calendar' => $calName, 'start' => $s->format('c'), 'end' => $e->format('c')];
					}
				}
			}
		}
		usort($out, fn ($a, $b) => strcmp($a['start'], $b['start']));
		return $out;
	}

	/** @return array{0:\DateTimeImmutable,1:\DateTimeImmutable} */
	private function span($ev): array {
		$tz = new \DateTimeZone(self::TZ);
		$allDay = !$ev->DTSTART->hasTime();
		$s = $allDay ? new \DateTimeImmutable($ev->DTSTART->getDateTime()->format('Y-m-d'), $tz) : \DateTimeImmutable::createFromInterface($ev->DTSTART->getDateTime());
		if (isset($ev->DTEND)) {
			$e = $allDay ? new \DateTimeImmutable($ev->DTEND->getDateTime()->format('Y-m-d'), $tz) : \DateTimeImmutable::createFromInterface($ev->DTEND->getDateTime());
		} else {
			$e = $s->modify($allDay ? '+1 day' : '+1 hour');
		}
		return [$s, $e];
	}
}
