<?php

namespace App\Support;

class DisposableEmailDomains
{
    /**
     * Common disposable / temporary email domains used by registration bots.
     *
     * @var array<int, string>
     */
    public const BLOCKED_DOMAINS = [
        'mailinator.com',
        'noyavip.com',
        'qvmao.com',
        '4heats.com',
        'guerrillamail.com',
        'guerrillamailblock.com',
        'guerrillamail.net',
        'guerrillamail.org',
        'guerrillamail.biz',
        'guerrillamail.de',
        'sharklasers.com',
        'grr.la',
        'pokemail.net',
        'spam4.me',
        'yopmail.com',
        'yopmail.fr',
        'yopmail.net',
        'cool.fr.nf',
        'jetable.fr.nf',
        'courriel.fr.nf',
        'moncourrier.fr.nf',
        'monemail.fr.nf',
        'monmail.fr.nf',
        'tempmail.com',
        'temp-mail.org',
        'temp-mail.io',
        'tempail.com',
        '10minutemail.com',
        '10minutemail.net',
        '10minutemail.org',
        '20minutemail.com',
        'trashmail.com',
        'trashmail.net',
        'trashmail.org',
        'trashmail.me',
        'throwawaymail.com',
        'maildrop.cc',
        'getnada.com',
        'nada.email',
        'Abyssmail.com',
        'boximail.com',
        'clrmail.com',
        'dropjar.com',
        'getairmail.com',
        'givmail.com',
        'inboxbear.com',
        'robot-mail.com',
        'tafmail.com',
        'vomoto.com',
        'zetmail.com',
        'fakeinbox.com',
        'mailnesia.com',
        'mailcatch.com',
        'dispostable.com',
        'mintemail.com',
        'mytemp.email',
        'mohmal.com',
        'emailondeck.com',
        'burnermail.io',
        'harakirimail.com',
        'mailnull.com',
        'spambog.com',
        'spambog.de',
        'spambog.ru',
        'crazymailing.com',
        'tempmailaddress.com',
        'tmpmail.net',
        'tmpmail.org',
        'generator.email',
        'emailfake.com',
        'fakemail.net',
        'tmail.ws',
        'moakt.com',
        'bareed.ws',
        'tmailinator.com',
        'binkmail.com',
        'bobmail.info',
        'chammy.info',
        'devnullmail.com',
        'letthemeatspam.com',
        'mailinater.com',
        'mailinator2.com',
        'notmailinator.com',
        'reallymymail.com',
        'reconmail.com',
        'safetymail.info',
        'sendspamhere.com',
        'sogetthis.com',
        'spambooger.com',
        'spamherelots.com',
        'spamhereplease.com',
        'spamthisplease.com',
        'streetwisemail.com',
        'suremail.info',
        'thisisnotmyrealemail.com',
        'tradermail.info',
        'veryrealemail.com',
        'zippymail.info',
    ];

    /**
     * Determine whether an email address belongs to a disposable or blocked domain.
     */
    public static function isDisposable(string $email): bool
    {
        $email = strtolower(trim($email));
        if (!str_contains($email, '@')) {
            return false;
        }

        $domain = substr(strrchr($email, '@'), 1);
        if (!$domain) {
            return false;
        }

        $blocked = array_map('strtolower', self::BLOCKED_DOMAINS);

        foreach ($blocked as $blockedDomain) {
            if ($domain === $blockedDomain || str_ends_with($domain, '.' . $blockedDomain)) {
                return true;
            }
        }

        return false;
    }
}
