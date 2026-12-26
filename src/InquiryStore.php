<?php

declare(strict_types=1);

namespace Chiero\ContactForm;

use PDO;
use PDOException;

/** お問い合わせの保存。SQLite と MySQL の両方で動く。 */
final class InquiryStore
{
    public function __construct(private readonly PDO $db)
    {
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        // submission_id が主キー＝同じ送信は、何度届いても1行にしかならない
        $db->exec('CREATE TABLE IF NOT EXISTS inquiries (
            submission_id CHAR(32) NOT NULL PRIMARY KEY,
            created_at DATETIME NOT NULL,
            name VARCHAR(50) NOT NULL,
            company VARCHAR(100) NOT NULL,
            email VARCHAR(254) NOT NULL,
            tel VARCHAR(50) NOT NULL,
            topic VARCHAR(50) NOT NULL,
            message TEXT NOT NULL,
            sender_hash CHAR(64) NOT NULL,
            mail_status VARCHAR(10) NOT NULL
        )' . ($mysql ? ' DEFAULT CHARSET=utf8mb4' : ''));
    }

    /** @param array<string, mixed> $config */
    public static function connect(array $config): self
    {
        return new self(new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 10,
        ]));
    }

    /**
     * @param array<string, string> $v
     * @return bool 新しく保存した時だけ true。同じ送信がもう在れば false
     */
    public function add(string $id, array $v, string $senderHash): bool
    {
        try {
            $this->db->prepare('INSERT INTO inquiries
                (submission_id, created_at, name, company, email, tel, topic, message, sender_hash, mail_status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
                $id, date('Y-m-d H:i:s'), $v['name'], $v['company'], $v['email'], $v['tel'],
                $v['topic'], $v['message'], $senderHash, 'pending',
            ]);
            return true;
        } catch (PDOException $e) {
            if ($e->getCode() === '23000' && $this->exists($id)) {
                return false;
            }
            throw $e;
        }
    }

    public function exists(string $id): bool
    {
        $s = $this->db->prepare('SELECT COUNT(*) FROM inquiries WHERE submission_id = ?');
        $s->execute([$id]);
        return (int) $s->fetchColumn() > 0;
    }

    public function setMailStatus(string $id, string $status): void
    {
        $this->db->prepare('UPDATE inquiries SET mail_status = ? WHERE submission_id = ?')->execute([$status, $id]);
    }

    public function countRecent(string $senderHash, int $seconds): int
    {
        $s = $this->db->prepare('SELECT COUNT(*) FROM inquiries WHERE sender_hash = ? AND created_at > ?');
        $s->execute([$senderHash, date('Y-m-d H:i:s', time() - $seconds)]);
        return (int) $s->fetchColumn();
    }

    /** @return iterable<array<string, mixed>> */
    public function all(): iterable
    {
        return $this->db->query('SELECT * FROM inquiries ORDER BY created_at, submission_id');
    }
}
