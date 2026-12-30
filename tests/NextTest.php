<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Support\Conditions;
use DreamFactory\Core\Alerts\Support\Next;
use PHPUnit\Framework\TestCase;

/** The advice names places as the menu of the admin interface does. */
class NextTest extends TestCase
{
    public function testPlacesHaveTheWordsOfTheMenu(): void
    {
        $mixed = [['reason' => 'not_allowed', 'check' => 'disk'], ['reason' => 'role_off', 'check' => 'cache']];

        $this->assertSame('Next: nothing if this was planned, else see Changes in the admin interface.', Next::afterCheck(Conditions::CHANGED, []));
        $this->assertSame('Next: look at the refused calls under Calls, which say why.', Next::afterCheck(Conditions::REFUSED, $mixed));
        $this->assertSame('Next: see "Is everything well" under Everything in the admin interface.', Next::afterCheck(Conditions::SERVER, $mixed));
        $this->assertSame('Next: look at Calls in the admin interface.', Next::afterCheck('of.a.later.version', []));
        $this->assertSame('Next: approve or deny it under AI agents.', Next::afterEvent('system.agent.access_requested'));
        $this->assertSame('Next: nothing if you expected this, else look at the agent under AI agents.', Next::afterEvent('system.agent.created'));
        $this->assertSame('Next: nothing if this was planned, else see Changes in the admin interface.', Next::afterEvent('system.role.1.updated'));
    }
}
