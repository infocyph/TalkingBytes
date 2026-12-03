<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Email\Config\ImapConfig;
use Infocyph\TalkingBytes\Email\Config\Pop3Config;
use Infocyph\TalkingBytes\Email\Email;
use Infocyph\TalkingBytes\Email\Enum\ImapSecurity;
use Infocyph\TalkingBytes\Email\Enum\Pop3Security;
use Infocyph\TalkingBytes\Email\Exception\MailboxConnectionException;

if (getenv('RUN_DOVECOT_TLS') !== '1') {
    return;
}

it('rejects untrusted Dovecot IMAP TLS certificates', function (ImapSecurity $security, int $port): void {
    $client = Email::mailbox()->usingImap(new ImapConfig('localhost', 'labmail', 'fixture-only-password', security: $security, port: $port));
    expect($client->connect(...))->toThrow(MailboxConnectionException::class);
})->with([[ImapSecurity::Ssl, 11993], [ImapSecurity::StartTlsRequired, 11430]]);

it('rejects untrusted Dovecot POP3 TLS certificates', function (Pop3Security $security, int $port): void {
    $client = Email::mailbox()->usingPop3(new Pop3Config('localhost', port: $port, security: $security, username: 'labmail', password: 'fixture-only-password'));
    expect($client->connect(...))->toThrow(MailboxConnectionException::class);
})->with([[Pop3Security::Ssl, 11995], [Pop3Security::StartTlsRequired, 11110]]);

it('qualifies trusted IMAP TLS and STARTTLS', function (ImapSecurity $security, int $port): void {
    $client = Email::mailbox()->usingImap(new ImapConfig('localhost', 'labmail', 'fixture-only-password', security: $security, port: $port));
    $client->connect();

    try {
        $inbox = $client->folder('INBOX');
        expect($inbox->status()->messages)->toBe(1);
        $refs = $inbox->query();
        expect($refs)->toHaveCount(1);
        $ref = $refs[0] ?? throw new RuntimeException('Missing TLS IMAP seed.');
        expect($inbox->fetchParsed($ref->uid)->subjectOrEmpty())->toBe('TLS fixture');
    } finally {
        $client->logout();
    }
})->with([[ImapSecurity::Ssl, 11993], [ImapSecurity::StartTlsRequired, 11430]]);

it('qualifies trusted POP3 TLS and STLS', function (Pop3Security $security, int $port): void {
    $client = Email::mailbox()->usingPop3(new Pop3Config('localhost', port: $port, security: $security, username: 'labmail', password: 'fixture-only-password'));
    $client->connect();

    try {
        expect($client->status()->messages)->toBe(1)
            ->and($client->fetchParsed(1)->subjectOrEmpty())->toBe('TLS fixture');
    } finally {
        $client->logout();
    }
})->with([[Pop3Security::Ssl, 11995], [Pop3Security::StartTlsRequired, 11110]]);

it('receives an IDLE arrival and reuses the Dovecot session after DONE', function (): void {
    $client = Email::mailbox()->usingImap(new ImapConfig('localhost', 'labmail', 'fixture-only-password', security: ImapSecurity::Ssl, port: 11993, timeoutSeconds: 15));
    $client->connect();

    try {
        $inbox = $client->folder('INBOX');
        expect($inbox->status()->messages)->toBe(1);
        expect(touch('build/dovecot-idle-ready'))->toBeTrue();
        $state = new class
        {
            public bool $received = false;
        };
        $inbox->watch(static function (string $line) use ($state): void {
            if (preg_match('/^\\* 2 EXISTS\\b/i', $line) === 1) {
                $state->received = true;
            }
        }, 20, static function () use ($state): bool {
            return $state->received;
        });
        expect($state->received)->toBeTrue()
            ->and($inbox->status()->messages)->toBe(2)
            ->and($inbox->query())->toHaveCount(2);
    } finally {
        $client->logout();
    }
});
