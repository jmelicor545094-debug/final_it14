<?php

namespace Tests\Unit;

use App\ActivityLog;
use PHPUnit\Framework\TestCase;

class ActivityLogTest extends TestCase
{
    public function test_known_and_unknown_activity_descriptions_redact_secrets_and_escape_html(): void
    {
        $this->assertSame('Signed in.', ActivityLog::describe('login', []));
        $this->assertSame('Exported Stock summary to Excel. Filters: none.', ActivityLog::describe('excel_export', ['report'=>'stock-summary','filters'=>[]]));
        $description = ActivityLog::describe('stock_adjustment', ['reason'=>'Damaged','before_quantity'=>11,'after_quantity'=>9,'batch_id'=>4,'notes'=>'<script>alert(1)</script>']);
        $this->assertStringContainsString('Damaged', $description);
        $this->assertStringNotContainsString('{', $description);
        $this->assertStringNotContainsString('private-token', ActivityLog::describe('audit_fixture', ['token'=>'private-token','password'=>'secret']));
        $this->assertSame('Name: <b>Gauze</b>.', ActivityLog::describe('unknown_action', ['name'=>'<b>Gauze</b>']));
    }

    public function test_all_implemented_actions_have_readable_descriptions_and_nested_secrets_are_removed(): void
    {
        $actions = [
            'login','logout','excel_export','stock_in','stock_out','stock_adjustment','stock_reversal',
            'delivery_received','delivery_reversed','order_created','order_status_changed','created','updated',
            'user_created','user_updated','profile_updated','password_changed','password_reset','email_changed',
            'account_deactivated','archived','restored','expiry_cleanup','expiry_settings_updated',
            'request_submitted','request_approved','request_rejected','permission_grant_revoked',
        ];
        foreach ($actions as $action) {
            $description = ActivityLog::describe($action, ['token'=>'hidden-fixture']);
            $this->assertNotSame('', $description);
            $this->assertStringNotContainsString('hidden-fixture', $description);
            $this->assertStringNotContainsString('{', $description);
            $this->assertNotSame('No additional details.', $description);
        }
        $text = ActivityLog::describe('unknown', ['nested'=>['apiKey'=>'hidden-fixture','passwordHash'=>'hidden-fixture','note'=>'Visible'],
            'note'=>'token=hidden-fixture', 'quantity'=>1200]);
        $this->assertStringContainsString('Visible',$text);
        $this->assertStringContainsString('1,200',$text);
        $this->assertStringNotContainsString('hidden-fixture',$text);
        $this->assertStringNotContainsString('{',$text);
    }

    public function test_action_labels_have_friendly_fallbacks(): void
    {
        $this->assertSame('Login', ActivityLog::actionLabel('login'));
        $this->assertSame('Excel export', ActivityLog::actionLabel('excel_export'));
        $this->assertSame('Stock out', ActivityLog::actionLabel('stock_out'));
        $this->assertSame('Mystery action', ActivityLog::actionLabel('mystery_action'));
    }
}
