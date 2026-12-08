<?php

declare(strict_types=1);

namespace OCA\KitaApp\Controller;

use OCA\KitaApp\Service\OccasionService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

class OccasionController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private OccasionService $occasions,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function index(): DataResponse {
		return new DataResponse($this->occasions->state($this->userSession->getUser()));
	}

	#[NoAdminRequired]
	public function show(int $id): DataResponse {
		return $this->guard(fn () => $this->occasions->detail($this->userSession->getUser(), $id));
	}

	#[NoAdminRequired]
	public function create(string $title, string $kind, string $day, string $time = '', string $place = '', string $info = '', bool $withKids = true, bool $useTasks = false, bool $useRides = false, array $tasks = []): DataResponse {
		return $this->guard(function () use ($title, $kind, $day, $time, $place, $info, $withKids, $useTasks, $useRides, $tasks) {
			return ['id' => $this->occasions->save($this->userSession->getUser(), null, compact('title', 'kind', 'day', 'time', 'place', 'info', 'withKids', 'useTasks', 'useRides', 'tasks'))];
		});
	}

	#[NoAdminRequired]
	public function update(int $id, string $title, string $kind, string $day, string $time = '', string $place = '', string $info = '', bool $withKids = true, bool $useTasks = false, bool $useRides = false, array $tasks = []): DataResponse {
		return $this->guard(function () use ($id, $title, $kind, $day, $time, $place, $info, $withKids, $useTasks, $useRides, $tasks) {
			$this->occasions->save($this->userSession->getUser(), $id, compact('title', 'kind', 'day', 'time', 'place', 'info', 'withKids', 'useTasks', 'useRides', 'tasks'));
			return $this->occasions->detail($this->userSession->getUser(), $id);
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): DataResponse {
		return $this->guard(function () use ($id) {
			$this->occasions->delete($this->userSession->getUser(), $id);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	public function respond(int $id, string $answer, int $adults = 0, array $kids = [], int $kidsN = 0, string $note = ''): DataResponse {
		return $this->change($id, fn () => $this->occasions->respond($this->userSession->getUser(), $id, $answer, $adults, $kids, $kidsN, $note));
	}

	#[NoAdminRequired]
	public function withdraw(int $id): DataResponse {
		return $this->change($id, fn () => $this->occasions->withdraw($this->userSession->getUser(), $id));
	}

	#[NoAdminRequired]
	public function claim(int $id, int $taskId): DataResponse {
		return $this->change($id, fn () => $this->occasions->claim($this->userSession->getUser(), $id, $taskId));
	}

	#[NoAdminRequired]
	public function ride(int $id, string $role, int $seats = 0, string $note = ''): DataResponse {
		return $this->change($id, fn () => $this->occasions->ride($this->userSession->getUser(), $id, $role, $seats, $note));
	}

	#[NoAdminRequired]
	public function rideRemove(int $id): DataResponse {
		return $this->change($id, fn () => $this->occasions->rideRemove($this->userSession->getUser(), $id));
	}

	#[NoAdminRequired]
	public function join(int $id, string $driver = '', string $passenger = ''): DataResponse {
		return $this->change($id, fn () => $this->occasions->join($this->userSession->getUser(), $id, $passenger, $driver));
	}

	/** Änderung ausführen und den neuen Stand des Anlasses zurückgeben. */
	private function change(int $id, callable $fn): DataResponse {
		return $this->guard(function () use ($id, $fn) {
			$fn();
			return $this->occasions->detail($this->userSession->getUser(), $id);
		});
	}

	private function guard(callable $fn): DataResponse {
		try {
			return new DataResponse($fn());
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\RuntimeException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}
}
