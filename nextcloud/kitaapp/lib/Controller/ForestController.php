<?php

declare(strict_types=1);

namespace OCA\KitaApp\Controller;

use OCA\KitaApp\Service\ForestService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class ForestController extends Controller {
	public function __construct(string $appName, IRequest $request, private ForestService $forest) {
		parent::__construct($appName, $request);
	}

	/** Überschneidet sich die Zeit mit Waldnutzung oder der Putzzeit einer anderen Familie? */
	#[NoAdminRequired]
	public function check(string $start, string $end, string $uid = ''): DataResponse {
		try {
			$tz = new \DateTimeZone('UTC');
			$conflicts = $this->forest->conflicts(new \DateTimeImmutable($start, $tz), new \DateTimeImmutable($end, $tz), $uid);
			return new DataResponse(['conflicts' => $conflicts]);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\Exception $e) {
			return new DataResponse(['error' => 'Die Zeit konnte nicht geprüft werden.'], Http::STATUS_BAD_REQUEST);
		}
	}
}
