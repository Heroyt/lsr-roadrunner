<?php

declare(strict_types=1);

namespace TestCases;

use Closure;
use LogicException;
use Lsr\Dto\Notice;
use Lsr\Enums\NoticeType;
use Lsr\Interfaces\SessionInterface;

/**
 * A store-backed session as apps run it in a worker (Redis, files): init() resumes the session named by the current
 * request's cookie, or starts a new one, and discards the state it held before.
 */
final class CookieSession implements SessionInterface
{
    public const string COOKIE = 'SESSID';

    /** @var array<string, array<string, mixed>> Stored session data by session ID */
    public array $store = [];
    private ?string $id = null;
    /** @var array<string, mixed>|null */
    private ?array $data = null;
    private int $created = 0;

    /**
     * @param  Closure(): array<mixed>  $cookies  Cookies of the current request
     */
    public function __construct(private readonly Closure $cookies) {
    }

    public static function getInstance(): static {
        throw new LogicException('The test session is not a singleton.');
    }

    public function init(): void {
        $id = ($this->cookies)()[self::COOKIE] ?? null;
        $this->id = is_string($id) && isset($this->store[$id]) ? $id : 'new-' . ++$this->created;
        $this->data = null;
    }

    public function close(): void {
        if ($this->id !== null) {
            $this->store[$this->id] = $this->data ?? $this->store[$this->id] ?? [];
        }
        $this->id = null;
        $this->data = null;
    }

    public function isInitialized(): bool {
        return $this->id !== null;
    }

    public function getStatus(): int {
        return $this->isInitialized() ? PHP_SESSION_ACTIVE : PHP_SESSION_NONE;
    }

    public function getParams(): array {
        return ['lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => false, 'httponly' => true];
    }

    public function setParams(
        int $lifetime,
        ?string $path = null,
        ?string $domain = null,
        ?bool $secure = null,
        ?bool $httponly = null,
    ): bool {
        return true;
    }

    public function get(string $key, mixed $default = null): mixed {
        return $this->load()[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void {
        $data = $this->load();
        $data[$key] = $value;
        $this->data = $data;
    }

    public function delete(string $key): void {
        $data = $this->load();
        unset($data[$key]);
        $this->data = $data;
    }

    public function clear(): void {
        $this->data = [];
    }

    public function getFlash(string $key, mixed $default = null): mixed {
        $flash = $this->get('flash', []);
        return is_array($flash) ? ($flash[$key] ?? $default) : $default;
    }

    public function flash(string $key, mixed $value): void {
        $flash = $this->get('flash', []);
        $flash = is_array($flash) ? $flash : [];
        $flash[$key] = $value;
        $this->set('flash', $flash);
    }

    public function flashError(string $message): void {
        $this->flashNotice(new Notice($message, NoticeType::ERROR));
    }

    public function flashSuccess(string $message): void {
        $this->flashNotice(new Notice($message, NoticeType::SUCCESS));
    }

    public function flashInfo(string $message): void {
        $this->flashNotice(new Notice($message, NoticeType::INFO));
    }

    public function flashWarning(string $message): void {
        $this->flashNotice(new Notice($message, NoticeType::WARNING));
    }

    public function flashNotice(Notice $notice): void {
        $notices = $this->getFlashMessages();
        $notices[] = $notice;
        $this->set('notices', $notices);
    }

    public function getFlashMessages(): array {
        $notices = $this->get('notices', []);
        $this->set('notices', []);
        return is_array($notices) ? array_values(array_filter($notices, static fn ($notice) => $notice instanceof Notice)) : [];
    }

    public function getCookieHeader(): string {
        return self::COOKIE . '=' . $this->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function load(): array {
        if ($this->id === null) {
            $this->init();
        }
        return $this->data ??= $this->store[$this->id] ?? [];
    }
}
