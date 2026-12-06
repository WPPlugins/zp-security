<?php

namespace Zpdock\Framework\Admin;

/**
 * Minimal flash-notice manager. Messages queued during a request (including
 * before a redirect) survive via a per-plugin transient and render once on
 * admin_notices (spec §2.7).
 *
 * The look is not this class's business: it hands each message to
 * {@see Notice}, so a queued flash and a notice a plugin prints by hand are the
 * same card.
 */
final class Notices
{
    /** @var array<string,self> */
    private static array $instances = [];

    private string $key;
    private bool $hooked = false;

    private function __construct(string $slug)
    {
        $this->key = "zpdock_{$slug}_notices";
    }

    public static function instance(string $slug): self
    {
        return self::$instances[$slug] ??= new self($slug);
    }

    public function error(string $message): void
    {
        $this->push('error', $message);
    }

    public function info(string $message): void
    {
        $this->push('info', $message);
    }

    public function success(string $message): void
    {
        $this->push('success', $message);
    }

    private function push(string $type, string $message): void
    {
        $queue   = get_transient($this->key);
        $queue   = is_array($queue) ? $queue : [];
        $queue[] = ['type' => $type, 'message' => $message];
        set_transient($this->key, $queue, 300);
        $this->hook();
    }

    private function hook(): void
    {
        if ($this->hooked) {
            return;
        }
        $this->hooked = true;
        add_action('admin_notices', [$this, 'render']);
    }

    public function render(): void
    {
        $queue = get_transient($this->key);
        if (!is_array($queue) || !$queue) {
            return;
        }
        delete_transient($this->key);

        foreach ($queue as $n) {
            Notice::render(esc_html((string) $n['message']), [
                'tone'        => (string) $n['type'],
                'dismissible' => true,
            ]);
        }
    }
}
