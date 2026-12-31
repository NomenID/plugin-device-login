<?php
/*
 * Copyright (c) 2025-2026 Yunyun (Wang Yaoze)
 * Licensed under the Apache License, Version 2.0.
 * See the LICENSE file in this repository for the full text.
 * Source: https://github.com/NomenID/plugin-device-login
 * Project: https://nomenid.org/w/plugin-device-login
 */

namespace Nomen\Plugin\DeviceLogin;

use Nomen\Src\Database;

final class Store
{
    private const TABLE = 'device_login_requests';

    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function sessionHash(): string
    {
        return hash('sha256', session_id());
    }

    public static function create(
        string $tokenHash,
        string $sessionHash,
        int $userId,
        string $code,
        string $redirectTo,
        string $ip,
        string $device,
        string $location,
        int $ttl,
        string $purpose = 'login'
    ): void {
        $now = time();
        $stmt = Database::getInstance()->prepare(
            'INSERT INTO ' . self::TABLE . ' (token_hash, session_hash, user_id, purpose, code, state, redirect_to, ip, device, location, created_at, expires_at)
             VALUES (:token, :session, :user, :purpose, :code, :state, :redirect, :ip, :device, :location, :created, :expires)'
        );
        $stmt->execute([
            ':token' => $tokenHash,
            ':session' => $sessionHash,
            ':user' => $userId,
            ':purpose' => $purpose,
            ':code' => $code,
            ':state' => 'pending',
            ':redirect' => $redirectTo,
            ':ip' => $ip,
            ':device' => $device,
            ':location' => $location,
            ':created' => gmdate('Y-m-d H:i:s', $now),
            ':expires' => gmdate('Y-m-d H:i:s', $now + $ttl),
        ]);
    }

    /** 同一账号只留一个待确认请求：新请求创建前把旧的 pending 作废。 */
    public static function expirePendingForUser(int $userId): void
    {
        $stmt = Database::getInstance()->prepare(
            'UPDATE ' . self::TABLE . ' SET state = :expired WHERE user_id = :user AND state = :pending'
        );
        $stmt->execute([
            ':expired' => 'expired',
            ':user' => $userId,
            ':pending' => 'pending',
        ]);
    }

    /** @return array<string,mixed>|null */
    public static function findForSession(string $token, string $sessionHash): ?array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT * FROM ' . self::TABLE . ' WHERE token_hash = :token AND session_hash = :session LIMIT 1'
        );
        $stmt->execute([
            ':token' => self::tokenHash($token),
            ':session' => $sessionHash,
        ]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /** @return array<string,mixed>|null */
    public static function findByUser(int $id, int $userId): ?array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT * FROM ' . self::TABLE . ' WHERE id = :id AND user_id = :user LIMIT 1'
        );
        $stmt->execute([
            ':id' => $id,
            ':user' => $userId,
        ]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /** @return array<int, array<string,mixed>> */
    public static function pendingForUser(int $userId, ?int $limit = null): array
    {
        $sql = 'SELECT * FROM ' . self::TABLE . '
                WHERE user_id = :user AND state = :state AND expires_at > :alive
                ORDER BY id DESC';
        if ($limit !== null) {
            $sql .= ' LIMIT ' . max(1, $limit);
        }
        $stmt = Database::getInstance()->prepare($sql);
        $stmt->execute([
            ':user' => $userId,
            ':state' => 'pending',
            ':alive' => gmdate('Y-m-d H:i:s'),
        ]);
        $rows = $stmt->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    public static function countRecentByIp(string $ip, int $seconds): int
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE ip = :ip AND created_at > :since'
        );
        $stmt->execute([
            ':ip' => $ip,
            ':since' => gmdate('Y-m-d H:i:s', time() - $seconds),
        ]);

        return (int)$stmt->fetchColumn();
    }

    public static function approve(int $id, int $userId): bool
    {
        $stmt = Database::getInstance()->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = :state, decided_at = :now
             WHERE id = :id AND user_id = :user AND state = :pending AND expires_at > :alive'
        );
        $stmt->execute([
            ':state' => 'approved',
            ':now' => gmdate('Y-m-d H:i:s'),
            ':id' => $id,
            ':user' => $userId,
            ':pending' => 'pending',
            ':alive' => gmdate('Y-m-d H:i:s'),
        ]);

        return $stmt->rowCount() === 1;
    }

    public static function hasApprovedForUser(int $userId): bool
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT 1 FROM ' . self::TABLE . '
             WHERE user_id = :user AND state IN (:approved, :consumed)
             LIMIT 1'
        );
        $stmt->execute([
            ':user' => $userId,
            ':approved' => 'approved',
            ':consumed' => 'consumed',
        ]);

        return (bool)$stmt->fetchColumn();
    }

    public static function invalidate(int $id): void
    {
        $stmt = Database::getInstance()->prepare(
            'UPDATE ' . self::TABLE . ' SET state = :state, decided_at = :now
             WHERE id = :id AND state = :pending'
        );
        $stmt->execute([
            ':state' => 'denied',
            ':now' => gmdate('Y-m-d H:i:s'),
            ':id' => $id,
            ':pending' => 'pending',
        ]);
    }

    public static function deny(int $id, int $userId): bool
    {
        $stmt = Database::getInstance()->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = :state, decided_at = :now
             WHERE id = :id AND user_id = :user AND state = :pending AND expires_at > :alive'
        );
        $stmt->execute([
            ':state' => 'denied',
            ':now' => gmdate('Y-m-d H:i:s'),
            ':id' => $id,
            ':user' => $userId,
            ':pending' => 'pending',
            ':alive' => gmdate('Y-m-d H:i:s'),
        ]);

        return $stmt->rowCount() === 1;
    }

    public static function consume(string $token, string $sessionHash): bool
    {
        $stmt = Database::getInstance()->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = :state, consumed_at = :now
             WHERE token_hash = :token AND session_hash = :session
               AND state = :approved AND expires_at > :alive'
        );
        $stmt->execute([
            ':state' => 'consumed',
            ':now' => gmdate('Y-m-d H:i:s'),
            ':token' => self::tokenHash($token),
            ':session' => $sessionHash,
            ':approved' => 'approved',
            ':alive' => gmdate('Y-m-d H:i:s'),
        ]);

        return $stmt->rowCount() === 1;
    }

    public static function expire(int $id): void
    {
        $stmt = Database::getInstance()->prepare(
            'UPDATE ' . self::TABLE . ' SET state = :expired WHERE id = :id AND state = :pending'
        );
        $stmt->execute([
            ':expired' => 'expired',
            ':id' => $id,
            ':pending' => 'pending',
        ]);
    }

    public static function prune(int $olderThanSeconds = 3600): int
    {
        $stmt = Database::getInstance()->prepare(
            'DELETE FROM ' . self::TABLE . ' WHERE expires_at < :cut'
        );
        $stmt->execute([':cut' => gmdate('Y-m-d H:i:s', time() - $olderThanSeconds)]);

        return $stmt->rowCount();
    }
}
