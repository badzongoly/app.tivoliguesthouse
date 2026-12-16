<?php
declare(strict_types=1);

namespace Tivoli\Service;

use Tivoli\Repository\StaffChatRepository;
use Tivoli\Security\PermissionDenied;

/** One property-wide room. Only chat messages and private read positions are shared with this service. */
final class StaffChatService
{
    private readonly StaffChatRepository $messages;

    public function __construct(private readonly AccessService $access, private readonly array $user)
    {
        $this->messages = new StaffChatRepository($access->repo);
    }

    public function permit(): string
    {
        $actor = (int)$this->user['id'];
        $name = $this->messages->staffName($actor, (int)$this->user['session_version']);
        if ($name === null) {
            throw new PermissionDenied('You need an active staff account to access Staff Chat.');
        }
        return $name;
    }

    public function history(?int $before, ?int $after): array
    {
        $this->permit();
        if ($before !== null && $after !== null) {
            throw new \InvalidArgumentException('Choose one direction.');
        }
        $rows = $this->messages->window($before, $after);
        $more = count($rows) > 40;
        if ($more) array_pop($rows);
        if ($after === null) $rows = array_reverse($rows);
        return ['messages'=>array_map([$this, 'present'], $rows), 'has_more'=>$more,
            'unread'=>$this->messages->unread((int)$this->user['id'])];
    }

    public function read(int $through): int
    {
        $this->permit();
        $actor = (int)$this->user['id'];
        $this->messages->markRead($actor, $through);
        return $this->messages->unread($actor);
    }

    public function send(string $key, string $text): array
    {
        $body = trim(str_replace(["\r\n", "\r"], "\n", $text), " \t\n");
        if (!preg_match('/\A[a-f0-9]{32}\z/', $key) || strlen($body) > 8000
            || !preg_match('/[^\p{Z}\p{C}]/u', $body) || mb_strlen($body, 'UTF-8') > 2000
            || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $body)) {
            throw new \InvalidArgumentException('Enter a message of up to 2,000 characters.');
        }

        // Lock before allocating an ID so simultaneous senders commit in cursor order.
        return $this->access->transaction(function () use ($key, $body) {
            $actor = (int)$this->user['id'];
            $name = $this->permit();
            $existing = $this->messages->sent($actor, $key);
            if ($existing) {
                if ($existing['body'] !== $body) {
                    throw new \DomainException('Message key already in use.');
                }
                return $this->present($existing);
            }
            if ($this->messages->recentCount($actor) >= 30) {
                throw new \OverflowException('Too many messages.');
            }
            $row = $this->messages->insert($actor, $name, $key, $body);
            $this->access->audit($actor, 'chat.sent', 'chat_message', (string)$row['id'], 'succeeded');
            return $this->present($row);
        });
    }

    private function present(array $row): array
    {
        return [
            'id'=>(int)$row['id'], 'mine'=>(int)$row['sender_id'] === (int)$this->user['id'],
            'author'=>$row['sender_name'], 'body'=>$row['body'], 'sent_at'=>\display_date($row['sent_at'])
        ];
    }
}
