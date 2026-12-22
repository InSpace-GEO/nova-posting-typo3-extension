<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Security;

use InSpace\NovaPublishing\Security\BackendAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PostingUserRulesTest extends TestCase
{
    public static function accounts(): iterable
    {
        $editor = ['uid' => 5, 'username' => 'nova', 'admin' => 0];
        yield 'normal editor' => [$editor, true];
        yield 'admin' => [['admin' => 1] + $editor, false];
        yield 'system maintainer' => [['uid' => 9] + $editor, false];
        yield 'signed-in user' => [['uid' => 2] + $editor, false];
        yield 'CLI user' => [['username' => '_cli_'] + $editor, false];
        yield 'no uid' => [['uid' => 0] + $editor, false];
    }

    #[Test]
    #[DataProvider('accounts')]
    public function onlyNormalAccountsAreEligible(array $row, bool $eligible): void
    {
        self::assertSame($eligible, BackendAccess::isEligibleAccount($row, 2, [9]));
    }

    #[Test]
    public function allowedGroupsLimitTheChoice(): void
    {
        self::assertTrue(BackendAccess::isInAllowedGroups('1,4', []), 'no setting: any group');
        self::assertTrue(BackendAccess::isInAllowedGroups('1,4', [4]));
        self::assertFalse(BackendAccess::isInAllowedGroups('1,4', [7]));
        self::assertFalse(BackendAccess::isInAllowedGroups('', [7]));
    }
}
