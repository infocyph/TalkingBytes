<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Email\Config\ImapConfig;
use Infocyph\TalkingBytes\Email\Config\Pop3Config;
use Infocyph\TalkingBytes\Email\Email;
use Infocyph\TalkingBytes\Email\Enum\ImapSecurity;
use Infocyph\TalkingBytes\Email\Enum\Pop3Security;
use Infocyph\TalkingBytes\Email\Exception\MailboxAuthenticationException;
use Infocyph\TalkingBytes\Email\Mailbox\MailboxSearch;

if (getenv('RUN_DOVECOT_INTEGRATION') !== '1') {
    return;
}

it('qualifies POP3 UIDL and reset against independently seeded Dovecot', function (): void {
    $mailbox = Email::mailbox()->usingPop3(new Pop3Config(
        '127.0.0.1',
        port: 11110,
        security: Pop3Security::None,
        username: 'labmail',
        password: 'fixture-only-password',
    ));
    $mailbox->connect();

    try {
        expect($mailbox->status()->messages)->toBe(12);
        $refs = $mailbox->listMessageRefs();
        $ids = array_map(static fn($ref): ?string => $ref->externalId, $refs);
        expect($ids)->toHaveCount(12)
            ->and(in_array(null, $ids, true))->toBeFalse()
            ->and(array_unique($ids))->toHaveCount(12);
        $first = $refs[0] ?? throw new RuntimeException('Missing POP3 seed.');
        expect($mailbox->fetchRaw($first->uid))->toContain("\r\n.dot-prefixed line")
            ->and($mailbox->fetchParsed($first->uid)->subjectOrEmpty())->toStartWith('Lab invoice ');
        $mailbox->delete($first->uid);
        expect($mailbox->status()->messages)->toBe(11);
        $mailbox->reset();
        expect($mailbox->status()->messages)->toBe(12);
    } finally {
        $mailbox->logout();
    }
});

it('qualifies authenticated IMAP copy and MOVE without expunging unrelated mail', function (): void {
    $mailbox = Email::mailbox()->usingImap(new ImapConfig(
        '127.0.0.1',
        'labmail',
        'fixture-only-password',
        security: ImapSecurity::None,
        port: 11430,
    ));
    $mailbox->connect();

    try {
        $inbox = $mailbox->folder('INBOX');
        expect($inbox->status()->messages)->toBe(12);
        $refs = $inbox->query(MailboxSearch::new()->all()->limit(12));
        expect($refs)->toHaveCount(12);
        $move = $inbox->query(MailboxSearch::new()->subjectContains('Lab invoice 2')->limit(2));
        $copy = $inbox->query(MailboxSearch::new()->subjectContains('Lab invoice 3')->limit(2));
        $unrelated = $inbox->query(MailboxSearch::new()->subjectContains('Lab invoice 4')->limit(2));
        expect($move)->toHaveCount(1)->and($copy)->toHaveCount(1)->and($unrelated)->toHaveCount(1);
        $moveUid = ($move[0] ?? throw new RuntimeException('Missing MOVE seed.'))->uid;
        $copyUid = ($copy[0] ?? throw new RuntimeException('Missing COPY seed.'))->uid;
        $unrelatedUid = ($unrelated[0] ?? throw new RuntimeException('Missing unrelated seed.'))->uid;
        expect($inbox->fetchParsed($moveUid)->subjectOrEmpty())->toBe('Lab invoice 2');
        $inbox->markSeen($moveUid);
        expect($inbox->query(MailboxSearch::new()->seen()->subjectContains('Lab invoice 2')))->toHaveCount(1);
        $inbox->markUnread($moveUid);
        expect($inbox->query(MailboxSearch::new()->unseen()->subjectContains('Lab invoice 2')))->toHaveCount(1);
        $mailbox->createFolder('LabArchive');
        $inbox->delete($unrelatedUid);
        $inbox->copy($copyUid, 'LabArchive');
        $inbox->move($moveUid, 'LabArchive');
        expect($inbox->status()->messages)->toBe(11)
            ->and($mailbox->status('LabArchive')->messages)->toBe(2)
            ->and($inbox->fetchParsed($unrelatedUid)->subjectOrEmpty())->toBe('Lab invoice 4');
    } finally {
        $mailbox->logout();
    }
});

it('rejects invalid IMAP credentials against Dovecot', function (): void {
    $mailbox = Email::mailbox()->usingImap(new ImapConfig(
        '127.0.0.1',
        'labmail',
        'incorrect',
        security: ImapSecurity::None,
        port: 11430,
    ));
    expect($mailbox->connect(...))->toThrow(MailboxAuthenticationException::class);
});
