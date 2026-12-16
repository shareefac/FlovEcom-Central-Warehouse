<?php

declare(strict_types=1);

namespace CW\Chat;

use CW\Auth\StaffIdentity;
use CW\Db;
use CW\Ui\DocLinks;

/**
 * CW numbers in a message become links (the owner's choice 3; PLAN 2.8, 4.11; the plan review's H4). A document's number "PREFIX-000123"
 * (document.number) opens its page by the one shared rule (Ui\DocLinks, also Approvals › Reviews'); an item's "CW-000123" (sku.code) its
 * item page. The page prints only the prefixes this reader may open (prefixes()); a click POSTs the number (never in a URL) to /ui/chat/go,
 * which checks again and answers the page's address; the page then checks a third time. "No such number" and "not yours to open" are the
 * same 404. Web addresses and the stores' order references stay plain text.
 */
final class ChatLinks
{
    /** Each document prefix => the permission of its page's route (ChatLinksTest checks it against the router, so they never drift). */
    public const TYPES = ['PO' => 'purchasing.view', 'GRN' => 'receiving.view', 'SINV' => 'invoices.view', 'SCN' => 'invoices.view', 'DN' => 'returns.view',
        'TRD' => 'documents.view', 'TRB' => 'documents.view', 'ADJ' => 'documents.view', 'SIN' => 'documents.view', 'SOUT' => 'documents.view',
        'TRF' => 'documents.view', 'REL' => 'documents.view', 'CNT' => 'documents.view', 'RPK' => 'documents.view', 'WO' => 'documents.view'];
    /** An item's code and its page's permission. */
    public const ITEM = 'CW';
    public const ITEM_PERM = 'catalogue.view';
    public const NUMBER = '/^([A-Z]{2,4})-([0-9]{6,10})$/D';

    /** The prefixes $who may open, in a fixed order. @return list<string> */
    public static function prefixes(StaffIdentity $who): array
    {
        $out = [];
        foreach (self::TYPES as $prefix => $perm) {
            if ($who->can($perm)) {
                $out[] = $prefix;
            }
        }
        if ($who->can(self::ITEM_PERM)) {
            $out[] = self::ITEM;
        }
        return $out;
    }

    /** The page of $number for $who, or null (no such number, or not theirs to open: the same answer). */
    public static function go(Db $db, StaffIdentity $who, string $number): ?string
    {
        if (preg_match(self::NUMBER, $number, $m) !== 1) {
            return null;
        }
        if ($m[1] === self::ITEM) {
            if (!$who->can(self::ITEM_PERM)) {
                return null;
            }
            $id = $db->value('SELECT id FROM sku WHERE code = ?', [$number]);
            return $id === null ? null : '/ui/items/' . (int) $id;
        }
        $perm = self::TYPES[$m[1]] ?? null;
        if ($perm === null || !$who->can($perm)) {
            return null;
        }
        $d = $db->one('SELECT id, doc_type, reverses_id FROM document WHERE number = ?', [$number]);
        if ($d === null || (string) $d['doc_type'] !== $m[1]) {
            return null;
        }
        return DocLinks::path((string) $d['doc_type'], (int) $d['id'], $d['reverses_id'] === null ? null : (int) $d['reverses_id']);
    }
}
