<?php
declare(strict_types=1);

/** Retain the shared historical UK-time conversion, omitting its timezone suffix. */
function auditDisplayDatetime(mixed $value): string
{
    return preg_replace('/ (?:GMT|BST)$/', '', admin_display_datetime($value));
}

function auditReadableLabel(string $key): string
{
    return [
        'booking_item'=>'Booking entry', 'credited_user_id'=>'Credited user ID', 'booking_ref'=>'Booking reference', 'event_id'=>'Ride ID', 'user'=>'User', 'person'=>'Person', 'horse'=>'Horse', 'settings'=>'Settings',
        'live_email'=>'Live email delivery', 'campaign_email'=>'Campaign email',
        'home'=>'Home page', 'global'=>'General site settings', 'company'=>'Company details',
        'footer'=>'Footer', 'footer.socials'=>'Footer social links', 'footer.partners'=>'Footer partners',
        'marketing'=>'Marketing', 'rider_notes'=>'Rider notes', 'events'=>'Events', 'purchasing'=>'Purchasing',
        'purchasing_paused_at'=>'Purchasing pause started',
        'purchasing_paused_seconds'=>'Total time purchasing has been paused',
        'purchasing_pause_message'=>'Public purchasing maintenance message',
        'auth_app_login_enabled'=>'Authenticator app login', 'remember_me_days'=>'Keep users signed in (days)',
        'email_enabled'=>'Email delivery', 'email_subject_prefix'=>'Email subject prefix',
        'email_subject_suffix'=>'Email subject suffix', 'email_from_email'=>'Sender email address',
        'email_from_name'=>'Sender name', 'new_role'=>'New role', 'target_email'=>'Affected login email',
        'owner_user_id'=>'Owning user ID', 'person_id'=>'Person ID', 'actor_role'=>'Acting user role',
        'before'=>'Before', 'after'=>'After', 'outcome'=>'Result', 'section'=>'Settings section',
    ][$key] ?? ucfirst(str_replace(['_', '.'], ' ', $key));
}

function auditReadableAction(string $key): string
{
    return [
        'finance.entry_credit'=>'Applied entry account credit', 'settings.update'=>'Changed settings', 'users.change_role'=>'Changed user role',
        'users.reset_password'=>'Reset user password', 'users.impersonation_start'=>'Started acting as user',
        'users.impersonation_end'=>'Stopped acting as user', 'users.archive'=>'Archived user',
        'users.delete'=>'Deleted user', 'archives.archive'=>'Archived record',
        'archives.restore'=>'Restored archived record', 'archives.purge'=>'Permanently deleted record',
        'ride_classes.save'=>'Saved master ride class', 'events.pricing_updated'=>'Changed event pricing',
        'events.attendee_ticket_added'=>'Added attendee ticket', 'entries.person_added'=>'Added or linked rider',
        'entries.horse_linked'=>'Linked horse', 'entries.rider_contact_updated'=>'Updated rider contact details',
        'permissions.update_action_restriction'=>'Changed action permissions',
        'email_delivery_issues.preferences_off'=>'Disabled email preferences after delivery issues',
    ][$key] ?? ucfirst(str_replace(['_', '.'], ' ', $key));
}

function auditReadableValue(mixed $value, string $field = ''): string
{
    if ($value === '[redacted]') return '[redacted]';
    if ($value === null) return 'Not set';
    if ($value === '') return 'Blank';
    if ($field === 'purchasing_paused_at' && is_numeric($value)) {
        return (int)$value === 0 ? 'Purchasing open (no active pause)' : auditDisplayDatetime((int)$value);
    }
    if ($field === 'purchasing_paused_seconds' && is_numeric($value)) {
        $seconds = (int)$value;
        return intdiv($seconds,3600).'h '.intdiv($seconds%3600,60).'m '.($seconds%60).'s';
    }
    if (is_bool($value) || preg_match('/(?:_enabled|_is_active|_opt_in|^is_active$|^show_)/', $field)) {
        if (in_array($value, [true,1,'1'], true)) return 'On';
        if (in_array($value, [false,0,'0'], true)) return 'Off';
    }
    if (is_array($value)) {
        $lines=[];
        foreach ($value as $key=>$item) $lines[]=(is_int($key) ? 'Item '.($key+1) : auditReadableLabel((string)$key)).': '.auditReadableValue($item,(string)$key);
        return $lines ? implode("\n",$lines) : 'None';
    }
    return (string)$value;
}

function auditReadableSummary(array $record): string
{
    $changes = $record['detail']['changes'] ?? [];
    if ($record['action_key'] === 'settings.update' && is_array($changes) && $changes) {
        $parts=[];
        foreach ($changes as $field=>$change) {
            if ($field === 'purchasing_paused_at') {
                $parts[] = empty($change['after']) ? 'Reopened purchasing' : 'Paused purchasing';
            } else {
                $parts[] = auditReadableLabel((string)$field).': '.auditReadableValue($change['before']??null,(string)$field).' → '.auditReadableValue($change['after']??null,(string)$field);
            }
            if (count($parts) === 3) break;
        }
        $text=implode('; ',$parts);
        if (count($changes)>3) $text.='; plus '.(count($changes)-3).' more changes';
        return mb_strimwidth($text,0,320,'…');
    }
    if ($record['action_key'] === 'finance.entry_credit') return 'Credit £'.number_format((float)($record['detail']['amount']??0),2).' for booking '.($record['detail']['booking_ref']??'').' — '.($record['detail']['reason']??'');
    if (isset($record['detail']['new_role'])) return 'New role: '.ucfirst((string)$record['detail']['new_role']);
    if (isset($record['detail']['target_email'])) return 'Affected login: '.(string)$record['detail']['target_email'];
    return $record['detail'] ? 'Recorded details available below.' : 'No additional detail was recorded for this action.';
}
