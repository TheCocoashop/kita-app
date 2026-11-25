<?php

declare(strict_types=1);

namespace OCA\KitaApp\Controller;

use OCA\KitaApp\Service\IdeaService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

class IdeaController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IdeaService $ideas,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function index(): DataResponse {
		return new DataResponse($this->ideas->state($this->userSession->getUser()));
	}

	#[NoAdminRequired]
	public function show(int $id): DataResponse {
		return $this->guard(fn () => $this->ideas->detail($this->userSession->getUser(), $id));
	}

	#[NoAdminRequired]
	public function create(string $title, string $body = ''): DataResponse {
		return $this->guard(fn () => ['id' => $this->ideas->create($this->userSession->getUser(), $title, $body)]);
	}

	#[NoAdminRequired]
	public function vote(int $id): DataResponse {
		return $this->guard(function () use ($id) {
			$this->ideas->vote($this->userSession->getUser(), $id);
			return $this->ideas->state($this->userSession->getUser());
		});
	}

	#[NoAdminRequired]
	public function comment(int $id, string $body): DataResponse {
		return $this->guard(function () use ($id, $body) {
			$this->ideas->comment($this->userSession->getUser(), $id, $body);
			return $this->ideas->detail($this->userSession->getUser(), $id);
		});
	}

	#[NoAdminRequired]
	public function reportComment(int $cid): DataResponse {
		return $this->guard(function () use ($cid) {
			$this->ideas->reportComment($this->userSession->getUser(), $cid);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	public function deleteComment(int $cid): DataResponse {
		return $this->guard(function () use ($cid) {
			$this->ideas->deleteComment($this->userSession->getUser(), $cid);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	public function status(int $id, string $status, string $note = ''): DataResponse {
		return $this->guard(function () use ($id, $status, $note) {
			$this->ideas->setStatus($this->userSession->getUser(), $id, $status, $note);
			return $this->ideas->detail($this->userSession->getUser(), $id);
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): DataResponse {
		return $this->guard(function () use ($id) {
			$this->ideas->delete($this->userSession->getUser(), $id);
			return ['ok' => true];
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
