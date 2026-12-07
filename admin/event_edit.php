<?php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';
require_once __DIR__.'/media_image_actions.php';
require_once dirname(__DIR__).'/old_image_library.php';

$isAdmin = (($currentUser['role'] ?? '') === 'admin') || ((int)($currentUser['level'] ?? 0) >= 4);
$eventId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$eventsReturnUrl = (string)($_SESSION['admin_list_returns']['events'] ?? 'events.php');
if (!preg_match('/^events\.php(?:\?[^#]*)?$/', $eventsReturnUrl)) $eventsReturnUrl = 'events.php';
$eventsReturnWithRow = $eventsReturnUrl . ($eventId > 0 ? '#event-' . $eventId : '');
$event = $eventId ? fetchEventById($pdo, $eventId) : null;
$pricingLocked = $eventId>0 && eventPricingLocked($pdo,$eventId);
if ($event && isThirdPartyEvent($event)) {
    header('Location: third_party_event_edit.php?id=' . $eventId);
    exit;
}
$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
$basePath = $basePath === '' ? '' : $basePath;
$eventTypes = fetchEventTypes($pdo);
$venues = fetchVenues($pdo);
// Keep the existing relationship selectable when its venue has been hidden.
$linkedVenueId = (int)($event['venue_id'] ?? 0);
if ($linkedVenueId > 0 && !in_array($linkedVenueId, array_map('intval', array_column($venues, 'id')), true)) {
    $linkedVenue = fetchVenueById($pdo, $linkedVenueId);
    if ($linkedVenue) $venues[] = $linkedVenue;
}
$eligibleOrganisers = fetchEligibleEventOrganisers($pdo);
$eventSettings = getSiteSettings($pdo);
$existingTypeId = is_array($event) ? (int)($event['event_type_id'] ?? 0) : 0;
$existingTypeName = is_array($event) ? (string)($event['event_type_name'] ?? '') : 'Ride';
$defaultEventType = findEventType($eventTypes, $existingTypeId, $existingTypeName);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? 'save_event');
    if (!$isAdmin) {
        $alerts[] = ['type' => 'danger', 'message' => 'Only admins can manage events.'];
    } elseif ($action==='add_attendee_ticket') {
        if ((int)($_POST['event_id']??0)!==$eventId) $alerts[]=['type'=>'danger','message'=>'The event ID does not match this editor. Reload the event before adding a ticket.'];
        else {
            $newTicketId=addEventAttendeeTicket($pdo,$eventId,$_POST,$alerts);
            if($newTicketId){
                adminAuditLog($pdo,'events.attendee_ticket_added',$currentUser,'event',$eventId,['pricing_row_id'=>$newTicketId]);
                $_SESSION['flash_success']='New ticket added. Existing ticket prices and bookings are unchanged. You can now assign its attendee menu.';
                header('Location: event_edit.php?id='.$eventId.'#entryFormList');exit;
            }
        }
    } elseif (!in_array($action,['save_event','upload_event_images','save_event_gallery','delete_event_image'],true)) {
        $alerts[]=['type'=>'danger','message'=>'Unknown event action.'];
    } elseif ($action==='save_event' && (int)($_POST['event_id']??0)!==$eventId) {
        $alerts[]=['type'=>'danger','message'=>'The event ID does not match this editor. Reload the event before saving.'];
    } elseif (in_array($action, ['upload_event_images', 'save_event_gallery', 'delete_event_image'], true)) {
        if (!$eventId || !$event) {
            $alerts[] = ['type' => 'danger', 'message' => 'Save the event before adding images.'];
        } else {
            $batch = mediaBatchGetOrCreate($pdo, 'event_images', 'event', $eventId, 'Event images: ' . (string)$event['title'], 'events');
            if ($action === 'delete_event_image') {
                admin_handle_image_delete($pdo, $batch, 'event_edit.php?id='.$eventId, $alerts, 'delete_event_image');
            } elseif ($action === 'upload_event_images') {
                $errors = [];
                $count = mediaBatchUpload($pdo, $batch, $_FILES['images'] ?? [], ['original'=>null, 'lg'=>1200, 'sm'=>300, 'xs'=>150], $errors);
                foreach ($errors as $error) $alerts[] = ['type'=>'danger', 'message'=>$error];
                if ($count) { $_SESSION['flash_success'] = $count . ($count === 1 ? ' event image uploaded.' : ' event images uploaded.'); header('Location: event_edit.php?id=' . $eventId); exit; }
            } else {
                $allowed = array_column(mediaBatchImages($pdo, (int)$batch['id'], true), null, 'id');
                foreach ((array)($_POST['image'] ?? []) as $imageId => $data) {
                    $imageId = (int)$imageId;
                    if (!isset($allowed[$imageId])) continue;
                    $pdo->prepare('UPDATE media_batch_images SET title=:title,alt_text=:alt,caption=:caption,display_order=:ord,archived=:archived,updated_at=NOW() WHERE id=:id AND batch_id=:batch')->execute([':title'=>trim((string)($data['title']??''))?:null, ':alt'=>trim((string)($data['alt_text']??''))?:null, ':caption'=>trim((string)($data['caption']??''))?:null, ':ord'=>(int)($data['display_order']??100), ':archived'=>!empty($data['archived'])?1:0, ':id'=>$imageId, ':batch'=>(int)$batch['id']]);
                }
                $_SESSION['flash_success'] = 'Event gallery saved.'; header('Location: event_edit.php?id=' . $eventId); exit;
            }
        }
    } else {
        // Pricing rows (per-event copy of a reusable pricing scheme)
        ensurePricingSchemeTables($pdo);
        ensureEventPricingTables($pdo);
        ensureDefaultPricingSchemes($pdo);

        $originalEventTypeId = is_array($event) ? (int)($event['event_type_id'] ?? 0) : 0;
        $newEventTypeId = (int)(findEventType($eventTypes, (int)($_POST['event_type_id'] ?? 0))['id'] ?? 0);
        $typeChanged = $originalEventTypeId > 0 && $newEventTypeId > 0 && $originalEventTypeId !== $newEventTypeId;

        // A confirmed browser-side type/template change posts its replacement rows.
        // Without that marker, retain the server-side default fallback for a type change.
        $pricingRows = [];
        $pricingRowsWereReplaced = !empty($_POST['pricing_rows_replaced']);
        if ($pricingLocked) {
            if ($typeChanged || $pricingRowsWereReplaced) $alerts[]=['type'=>'danger','message'=>'Pricing is locked while entries are open or recorded entries exist.'];
            // Disabled pricing controls are deliberately absent from an ordinary edit POST.
            $pricingRows=fetchEventPricingRows($pdo,$eventId);
            if (array_key_exists('event_row_class_name',$_POST)) {
                $postedRows=parseEventPricingRowsFromPost($_POST,$alerts);
                if(eventPricingComparableRows($postedRows)!==eventPricingComparableRows($pricingRows))$alerts[]=['type'=>'danger','message'=>'Pricing is locked while entries are open or recorded entries exist.'];
            }
        }
        if (!$pricingLocked && (!$typeChanged || $pricingRowsWereReplaced)) {
            $pricingRows = parseEventPricingRowsFromPost($_POST, $alerts);
            if (!$pricingRows) {
                // Don't save the event if the pricing rows are invalid/empty.
                // This keeps "Classes" required for public entry forms.
                $eventId = $eventId > 0 ? $eventId : 0;
            }
        }

        if (!$pricingLocked && $pricingRows && ridePricingReady($pdo) && in_array($newEventTypeId,rideTypeIds($pdo),true)) {
            try {
                if (!$eventId || $pricingRowsWereReplaced || $typeChanged) {
                    $appliedId=(int)($_POST['applied_pricing_scheme_id']??0) ?: fetchDefaultPricingSchemeIdForEventType($pdo,$newEventTypeId);
                    if (!isMasterRideScheme($pdo,$appliedId) || !in_array($newEventTypeId,fetchPricingSchemeEventTypeIds($pdo,$appliedId),true)) throw new RuntimeException('Select a pricing scheme assigned to this ride type.');
                    $pricingRows=resolveRideSchemeEventRows($pdo,$appliedId,$pricingRows);
                } else {
                    $keys=array_keys(array_filter((array)($_POST['event_row_class_name']??[]),static fn($name)=>trim((string)$name)!==''));
                    $pricingRows=preserveRideEventSnapshotRows(fetchEventPricingRows($pdo,$eventId),$pricingRows,$keys);
                }
            } catch(RuntimeException $e) {$alerts[]=['type'=>'danger','message'=>$e->getMessage()];}
        }

        if (!$pricingLocked && $eventId && $event && ridePricingReady($pdo)) {
            $candidate=$event;
            $candidate['status']=(string)($_POST['status']??$event['status']);
            $candidate['event_date']=(string)($_POST['event_date']??$event['event_date']);
            foreach(['entry_open','non_member_entry_open'] as $field) {
                $candidate[$field.'_at']=!empty($_POST[$field.'_date'])?trim($_POST[$field.'_date'].' '.($_POST[$field.'_time']??'00:00')):null;
            }
            if(eventPricingEntriesOpen($candidate) && ($typeChanged || eventPricingComparableRows(fetchEventPricingRows($pdo,$eventId))!==eventPricingComparableRows($pricingRows))) {
                $alerts[]=['type'=>'danger','message'=>'Save updated pricing before publishing/opening entries. Keep this event as a draft (or set a future opening time), save the new rates, then publish it.'];
            }
        }

        $postedType=findEventType($eventTypes,$newEventTypeId,'');
        if (($postedType['form_profile']??'ride')==='attendees') {
            $postedForm=json_decode((string)($_POST['entry_form_json']??'[]'),true);
            if (is_array($postedForm)) attendee_validate_ticket_rules($postedForm,$pricingRows,$alerts);
        }

        if (!$alerts && ($pricingLocked || ($typeChanged && !$pricingRowsWereReplaced) || $pricingRows)) {
            $savedEventId = saveEvent($pdo, $_POST, $alerts);
            if ($savedEventId) {
                $savedEventId = (int)$savedEventId;

                if ($typeChanged && !$pricingRowsWereReplaced) {
                    $schemeId = fetchDefaultPricingSchemeIdForEventType($pdo, $newEventTypeId);
                    if ($schemeId) {
                        if(!copyPricingSchemeToEvent($pdo, $schemeId, $savedEventId))$alerts[]=['type'=>'danger','message'=>'The pricing scheme could not be applied. Reload the event and check that entries have not opened.'];
                    } else {
                        $alerts[] = ['type' => 'danger', 'message' => 'No default pricing scheme is set for this event type.'];
                    }
                } elseif (!$pricingLocked) {
                    if (!replaceEventPricingRows($pdo, $savedEventId, $pricingRows, !$eventId)) {
                        $alerts[]=['type'=>'danger','message'=>'Pricing could not be saved. Entries may have opened while you were editing. Reload the event.'];
                    }
                }

                // Keep legacy classes_offered synced for the existing public entry form.
                if(!$pricingLocked)syncEventClassesOfferedFromPricingRows($pdo, $savedEventId);

                $entryFormPosted = json_decode($_POST['entry_form_json'] ?? '[]', true);
                $componentEnabled = [];
                if (is_array($entryFormPosted)) {
                    foreach ($entryFormPosted as $block) {
                        if (!is_array($block)) {
                            continue;
                        }
                        if (($block['type'] ?? '') === 'component' && !empty($block['enabled'])) {
                            $cid = (int)($block['component_id'] ?? 0);
                            if ($cid > 0) {
                                $componentEnabled[$cid] = 1;
                            }
                        }
                    }
                }
                $_POST['component_enabled'] = $componentEnabled;
                $componentAlerts = [];
                saveEventEntryComponents($pdo, (int)$savedEventId, $_POST, $componentAlerts);
                $alerts = array_merge($alerts, $componentAlerts);

                // Only show success if there are no blocking errors from the pricing logic.
                $hasDanger = false;
                foreach ($alerts as $a) {
                    if (($a['type'] ?? '') === 'danger') { $hasDanger = true; break; }
                }
                if (!$hasDanger) {
                    $_SESSION['flash_success'] = 'Event saved.';
                    header('Location: event_edit.php?id=' . (int)$savedEventId);
                    exit;
                }
            }
        }
    }
}

$event = $event ?? [
    'id' => 0,
    'title' => '',
    'event_date' => '',
    'end_date' => '',
    'start_time' => (string)$eventSettings['event_default_start_time'],
    'end_time' => (string)$eventSettings['event_default_end_time'],
    'venue' => '',
    'venue_id' => 0,
    'organiser' => '',
    'organiser_user_id' => 0,
    'classes_offered' => '',
    'entry_open_at' => null,
    'non_member_entry_open_at' => null,
    'entry_close_at' => null,
    'send_reminder_emails' => 0,
    'late_entries_enabled' => !empty($eventSettings['event_late_entries_enabled']) ? 1 : 0,
    'late_entry_close_at' => null,
    'late_entry_fee' => (string)$eventSettings['event_late_entry_fee'],
    'status' => 'draft',
    'description' => '',
    'details_html' => '',
    'event_type' => $defaultEventType['name'] ?? 'Ride',
    'event_type_id' => $defaultEventType['id'] ?? null,
    'capacity_enabled' => 0,
    'capacity_limit' => 50,
];
$event['venue'] = $event['venue'] ?: ($event['venue_name'] ?? '');
$selectedEventType = findEventType($eventTypes, (int)($event['event_type_id'] ?? 0), (string)($event['event_type_name'] ?? $event['event_type'] ?? 'ride'));
$event['event_type'] = $selectedEventType['name'] ?? ($event['event_type'] ?? 'ride');
$event['event_type_id'] = $selectedEventType['id'] ?? ($event['event_type_id'] ?? null);
$event['event_type_label'] = $selectedEventType['name'] ?? ucfirst((string)($event['event_type'] ?? 'ride'));
$eventTypeSelectedId = (int)($event['event_type_id'] ?? 0);
$eventImageBatch = $eventId ? mediaBatchGetOrCreate($pdo, 'event_images', 'event', $eventId, 'Event images: ' . (string)$event['title'], 'events') : null;
$eventImages = $eventImageBatch ? mediaBatchImages($pdo, (int)$eventImageBatch['id'], true) : [];
$selectedVenueId = (int)($event['venue_id'] ?? 0);
$entryComponentsAll = fetchEntryComponents($pdo, $eventTypeSelectedId, true);
$eventComponents = $eventId ? fetchEventEntryComponents($pdo, $eventId, $eventTypeSelectedId) : [];
$eventComponentsById = [];
foreach ($eventComponents as $comp) {
    $eventComponentsById[(int)($comp['id'] ?? 0)] = $comp;
}
$entryFormConfig = event_entry_form($event, $eventComponents);
// Bring legacy auto-included attendee menus into the editor so each can be linked to tickets.
if (($event['form_profile']??'ride')==='attendees') {
    foreach($eventComponents as $component) {
        if(($component['component_scope']??'booking')!=='attendee')continue;
        $present=false;foreach($entryFormConfig as $block)if(($block['type']??'')==='component'&&(int)($block['component_id']??0)===(int)$component['id'])$present=true;
        if(!$present)$entryFormConfig[]=['type'=>'component','component_id'=>(int)$component['id'],'label'=>$component['name'],'enabled'=>true];
    }
}

$entryOpenAt = $event['entry_open_at'] ?? null;
$nonMemberEntryOpenAt = $event['non_member_entry_open_at'] ?? null;
$entryCloseAt = $event['entry_close_at'] ?? null;
$lateEntryCloseAt = $event['late_entry_close_at'] ?? null;
$entryOpenDate = $entryOpenAt ? date('Y-m-d', strtotime((string)$entryOpenAt)) : '';
$entryOpenTime = $entryOpenAt ? date('H:i', strtotime((string)$entryOpenAt)) : '';
$nonMemberEntryOpenDate = $nonMemberEntryOpenAt ? date('Y-m-d', strtotime((string)$nonMemberEntryOpenAt)) : '';
$nonMemberEntryOpenTime = $nonMemberEntryOpenAt ? date('H:i', strtotime((string)$nonMemberEntryOpenAt)) : '';
$entryCloseDate = $entryCloseAt ? date('Y-m-d', strtotime((string)$entryCloseAt)) : '';
$entryCloseTime = $entryCloseAt ? date('H:i', strtotime((string)$entryCloseAt)) : '';
$lateEntryCloseDate = $lateEntryCloseAt ? date('Y-m-d', strtotime((string)$lateEntryCloseAt)) : '';
$lateEntryCloseTime = $lateEntryCloseAt ? date('H:i', strtotime((string)$lateEntryCloseAt)) : '';
$scheduleDefaults = $event['event_date'] ? event_date_defaults((string)$event['event_date'], $eventSettings) : null;
$entryOpenDefaultDate = (string)($scheduleDefaults['entry_open_date'] ?? '');
$nonMemberEntryOpenDefaultDate = (string)($scheduleDefaults['non_member_entry_open_date'] ?? '');
$entryCloseDefaultDate = (string)($scheduleDefaults['entry_close_date'] ?? '');
$lateEntryCloseDefaultDate = (string)($scheduleDefaults['late_entry_close_date'] ?? '');
$displayOpenDate = $entryOpenDate ?: $entryOpenDefaultDate;
$displayNonMemberOpenDate = $nonMemberEntryOpenDate ?: $nonMemberEntryOpenDefaultDate;
$displayCloseDate = $entryCloseDate ?: $entryCloseDefaultDate;
$displayOpenTime = $entryOpenTime ?: (string)$eventSettings['event_member_open_time'];
$displayNonMemberOpenTime = $nonMemberEntryOpenTime ?: (string)$eventSettings['event_non_member_open_time'];
$displayCloseTime = $entryCloseTime ?: (string)$eventSettings['event_entry_close_time'];
$displayLateEntryCloseDate = $lateEntryCloseDate ?: $lateEntryCloseDefaultDate;
$displayLateEntryCloseTime = $lateEntryCloseTime ?: (string)$eventSettings['event_late_entry_close_time'];
$lateOpenTimestamp = !empty($event['late_entry_open_at']) ? eventLateEntryOpeningTime($event) : ($displayCloseDate ? app_local_datetime($displayCloseDate.' '.$displayCloseTime)->getTimestamp() + (int)$eventSettings['event_late_entry_reopen_hours']*3600 : null);
$displayLateEntryOpen = $lateOpenTimestamp ? (new DateTimeImmutable('@'.$lateOpenTimestamp))->setTimezone(new DateTimeZone('Europe/London')) : null;
$weekdayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

// Pricing schemes + per-event pricing rows (Option A: classes live inside schemes, events get a copy)
ensurePricingSchemeTables($pdo);
ensureEventPricingTables($pdo);
ensureDefaultPricingSchemes($pdo);

// Default scheme rows per event type (used for client-side reset when event type changes).
$defaultPricingRowsByType = [];
$defaultPricingSchemeIdsByType = [];
foreach ($eventTypes as $t) {
    $tid = (int)($t['id'] ?? 0);
    if ($tid <= 0) {
        continue;
    }
    $sid = fetchDefaultPricingSchemeIdForEventType($pdo, $tid);
    if (!$sid) {
        continue;
    }
    $defaultPricingSchemeIdsByType[$tid] = $sid;
    $rows = fetchPricingSchemeRows($pdo, (int)$sid);
        $defaultPricingRowsByType[$tid] = array_values(array_map(static function (array $r): array {
            return [
                'sort_order' => (int)($r['sort_order'] ?? 10),
                'class_code' => (string)($r['class_code'] ?? ''),
                'class_group' => (string)($r['class_group'] ?? ''),
                'class_name' => (string)($r['class_name'] ?? ''),
                'price' => (string)($r['price'] ?? '0'),
                'foreign_recognition_price' => $r['foreign_recognition_price'] !== null ? (string)$r['foreign_recognition_price'] : '',
                'is_member_price' => !empty($r['is_member_price']) ? 1 : 0,
                'is_junior_ride' => !empty($r['is_junior_ride']) ? 1 : 0,
                'rider_eligibility' => $r['rider_eligibility'] ?? (!empty($r['is_junior_ride']) ? 'junior' : 'senior'),
                'enabled' => 1,
            ];
        }, $rows));
}

// Templates offered in the event editor. A template is copied into the event,
// so later edits to the template never alter an existing event.
$pricingSchemeOptions = [];
foreach (fetchPricingSchemes($pdo) as $scheme) {
    $schemeId = (int)($scheme['id'] ?? 0);
    $typeIds = array_map('intval', array_column((array)($scheme['event_types'] ?? []), 'id'));
    if ($schemeId <= 0 || !$typeIds) {
        continue;
    }
    $schemeRows = array_values(array_map(static function (array $r): array {
        return [
            'sort_order' => (int)($r['sort_order'] ?? 10),
            'class_code' => (string)($r['class_code'] ?? ''),
            'class_group' => (string)($r['class_group'] ?? ''),
            'class_name' => (string)($r['class_name'] ?? ''),
            'price' => (string)($r['price'] ?? '0'),
            'foreign_recognition_price' => $r['foreign_recognition_price'] !== null ? (string)$r['foreign_recognition_price'] : '',
            'is_member_price' => !empty($r['is_member_price']) ? 1 : 0,
            'is_junior_ride' => !empty($r['is_junior_ride']) ? 1 : 0,
            'rider_eligibility' => $r['rider_eligibility'] ?? (!empty($r['is_junior_ride']) ? 'junior' : 'senior'),
            'enabled' => 1,
        ];
    }, fetchPricingSchemeRows($pdo, $schemeId)));
    $pricingSchemeOptions[] = ['id' => $schemeId, 'name' => (string)($scheme['name'] ?? ''), 'event_type_ids' => $typeIds, 'rows' => $schemeRows];
}

// Pricing rows for this event (persisted copy), or defaults for new events.
$eventPricingRows = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$pricingLocked) {
    $names = (array)($_POST['event_row_class_name'] ?? []);
    $codes = (array)($_POST['event_row_class_code'] ?? []);
    $groups = (array)($_POST['event_row_class_group'] ?? []);
    $prices = (array)($_POST['event_row_price'] ?? []);
    $foreignPrices = (array)($_POST['event_row_foreign_recognition_price'] ?? []);
    $sort = (array)($_POST['event_row_sort'] ?? []);
    $member = (array)($_POST['event_row_is_member_price'] ?? []);
    $junior = (array)($_POST['event_row_is_junior_ride'] ?? []);
    $enabled = (array)($_POST['event_row_enabled'] ?? []);
    foreach (array_keys($names) as $key) {
        $eventPricingRows[] = [
            'id' => preg_match('/^id(\d+)$/D',(string)$key,$rowIdMatch)?(int)$rowIdMatch[1]:0,
            'sort_order' => (int)($sort[$key] ?? 0),
            'class_code' => (string)($codes[$key] ?? ''),
            'class_group' => (string)($groups[$key] ?? ''),
            'class_name' => (string)($names[$key] ?? ''),
            'price' => (string)($prices[$key] ?? '0'),
            'foreign_recognition_price' => (string)($foreignPrices[$key] ?? ''),
            'is_member_price' => !empty($member[$key]) ? 1 : 0,
            'is_junior_ride' => !empty($junior[$key]) ? 1 : 0,
            'rider_eligibility' => (string)(($_POST['event_row_rider_eligibility'][$key] ?? '') ?: (!empty($junior[$key]) ? 'junior' : 'senior')),
            'enabled' => !empty($enabled[$key]) ? 1 : 0,
        ];
    }
} elseif ($eventId > 0) {
    $eventPricingRows = fetchEventPricingRows($pdo, $eventId);
    if (!$eventPricingRows) {
        migrateEventClassesOfferedToPricingRows($pdo, $eventId);
        $eventPricingRows = fetchEventPricingRows($pdo, $eventId);
    }
    if (!$eventPricingRows && $pricingLocked) {
        // Show historical legacy prices without writing new rows or loading current rates.
        foreach((array)json_decode((string)($event['classes_offered']??'[]'),true) as $i=>$legacy) {
            if(!is_array($legacy))continue;
            $eventPricingRows[]=['id'=>0,'sort_order'=>($i+1)*10,'class_name'=>(string)($legacy['label']??$legacy['code']??'Class'),'class_code'=>(string)($legacy['code']??''),'class_group'=>'','price'=>price_to_number($legacy['price']??0),'foreign_recognition_price'=>null,'is_member_price'=>0,'is_junior_ride'=>0,'rider_eligibility'=>'all','enabled'=>1];
        }
    }
} else {
    $sid = fetchDefaultPricingSchemeIdForEventType($pdo, $eventTypeSelectedId);
    if ($sid) {
        $rows = fetchPricingSchemeRows($pdo, (int)$sid);
        foreach ($rows as $r) {
            $eventPricingRows[] = [
                'id' => 0,
                'sort_order' => (int)($r['sort_order'] ?? 10),
                'class_code' => (string)($r['class_code'] ?? ''),
                'class_group' => (string)($r['class_group'] ?? ''),
                'class_name' => (string)($r['class_name'] ?? ''),
                'price' => (string)($r['price'] ?? '0'),
                'foreign_recognition_price' => $r['foreign_recognition_price'] !== null ? (string)$r['foreign_recognition_price'] : '',
                'is_member_price' => !empty($r['is_member_price']) ? 1 : 0,
                'is_junior_ride' => !empty($r['is_junior_ride']) ? 1 : 0,
                'rider_eligibility' => $r['rider_eligibility'],
                'enabled' => 1,
            ];
        }
    }
}

admin_layout_start($eventId ? 'Edit Event' : 'Add Event', 'events');
?>
<style>
    .section-card { background: #fff; border: 1px solid rgba(0,0,0,0.06); border-radius: 12px; padding: 1rem 1.25rem; margin-bottom: 1rem; box-shadow: 0 8px 20px rgba(0,0,0,0.04);}
    .section-title { font-weight: 700; margin-bottom: 0.25rem; }
    .section-sub { color: #6c757d; margin-bottom: 0.75rem; font-size: 0.95rem;}
    .fixed-actions { position: sticky; bottom: 0; background: rgba(245,247,243,0.92); border-top: 1px solid rgba(0,0,0,0.06); padding: 0.75rem 0; backdrop-filter: blur(4px); }
    .pricing-table { width: 100%; border-collapse: separate; border-spacing: 0; }
    .pricing-table th { font-size: 0.85rem; letter-spacing: .02em; text-transform: uppercase; color: rgba(0,0,0,.55); background: rgba(0,0,0,.02); border-bottom: 1px solid rgba(0,0,0,.08); padding: 0.55rem; }
    .pricing-table td { border-bottom: 1px solid rgba(0,0,0,.06); padding: 0.5rem; vertical-align: middle; }
    .pricing-table .compact { width: 1%; white-space: nowrap; }
    .pricing-table .price-input { width: 120px; }
    .pricing-table .code-input { width: 160px; }
    .pricing-table .name-input { min-width: 240px; }
    .pricing-table .row-muted { color: rgba(0,0,0,.5); }
    .pricing-table .remove-btn { white-space: nowrap; }
    .component-row { border: 1px solid rgba(0,0,0,0.06); border-radius: 8px; padding: 0.75rem; display: grid; grid-template-columns: 1fr 1fr; gap: 0.5rem 1rem; align-items: center; }
    .component-row .meta { font-size: 0.9rem; color: #6c757d; }
    .component-row .controls { display: flex; gap: 0.5rem; flex-wrap: wrap; }
    .component-grid { display: grid; gap: 0.75rem; }
    @media (max-width: 767.98px) {
        .section-card { padding: 1rem; }
        .fixed-actions { flex-direction: column; align-items: stretch; }
        .fixed-actions .btn { width: 100%; }
    }
</style>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <div class="small text-muted"><?php echo $eventId ? 'Edit event' : 'Add new event'; ?></div>
        <h5 class="mb-0"><?php echo $eventId ? h($event['title']) : 'New Event'; ?></h5>
    </div>
    <div class="admin-page-actions">
        <?php if ($eventId): ?>
            <?php $viewUrl = $siteBase . '/events/' . $eventId . '-' . slugify((string)($event['title'] ?? 'event')); ?>
            <a class="btn btn-outline-success has-icon" href="<?php echo h($viewUrl); ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye btn-icon"></i><span class="btn-label">View Event</span></a>
        <?php endif; ?>
        <a class="btn btn-outline-secondary has-icon" href="<?php echo h($eventsReturnWithRow); ?>"><i class="fa-solid fa-arrow-left btn-icon"></i><span class="btn-label">Back To List</span></a>
    </div>
</div>

<div class="card-soft p-4">
    <form method="POST">
        <input type="hidden" name="pricing_rows_replaced" id="pricingRowsReplaced" value="<?php echo !empty($_POST['pricing_rows_replaced'])?'1':'0'; ?>">
        <input type="hidden" name="applied_pricing_scheme_id" id="appliedPricingSchemeId" value="<?php echo (int)($_POST['applied_pricing_scheme_id']??(!$eventId?($defaultPricingSchemeIdsByType[$eventTypeSelectedId]??0):0)); ?>">
        <input type="hidden" name="action" value="save_event">
        <input type="hidden" name="event_id" value="<?php echo h((string)$event['id']); ?>">
        <input type="hidden" name="venue" id="venue_name_input" value="<?php echo h($event['venue']); ?>">

        <div class="section-card">
            <div class="section-title">Event Details</div>
            <div class="section-sub">Type, venue, title, and organiser</div>
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">Event type</label>
                    <select name="event_type_id" class="form-select">
                        <?php foreach ($eventTypes as $type): ?>
                            <?php $isSelected = $eventTypeSelectedId === (int)($type['id'] ?? 0); ?>
                            <option value="<?php echo (int)($type['id'] ?? 0); ?>" <?php echo $isSelected ? 'selected' : ''; ?>>
                                <?php echo h($type['name'] ?? ''); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="row g-3 mt-1">
                <div class="col-md-4">
                    <label class="form-label">Venue</label>
                    <select name="venue_id" id="venue_id" class="form-select">
                        <option value="0"<?php echo $selectedVenueId === 0 ? ' selected' : ''; ?>>Choose venue...</option>
                        <?php foreach ($venues as $v): ?>
                            <?php
                            $vid = (int)($v['id'] ?? 0);
                            $vName = (string)($v['name'] ?? '');
                            $vPostcode = (string)($v['postcode'] ?? '');
                            $selected = $selectedVenueId === $vid ? ' selected' : '';
                            $label = $vName . ($vPostcode ? " ({$vPostcode})" : '');
                            ?>
                            <option value="<?php echo $vid; ?>" <?php echo $selected; ?> data-name="<?php echo h($vName); ?>"><?php echo h($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="small text-muted mt-1">Choose the venue first. New events will use this to pre-fill the title.</div>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Event title</label>
                    <input type="text" name="title" id="event_title_input" class="form-control" required value="<?php echo h($event['title']); ?>">
                    <div class="small text-muted mt-1">Pre-filled from the venue for new events, but you can edit it.</div>
                </div>
            </div>
            <div class="row g-3 mt-1">
                <div class="col-md-4">
                    <label class="form-label">Organiser</label>
                    <?php
                        $selectedOrganiserUserId = (int)($_POST['organiser_user_id'] ?? $event['organiser_user_id'] ?? 0);
                        $legacyOrganiser = trim((string)($event['organiser'] ?? ''));
                        $committeeSelected = ($_SERVER['REQUEST_METHOD'] === 'POST')
                            ? (($_POST['organiser_user_id'] ?? '') === 'committee')
                            : ($selectedOrganiserUserId === 0 && $legacyOrganiser === 'Committee');
                        $hasSelectedOrganiser = $committeeSelected;
                    ?>
                    <select name="organiser_user_id" class="form-select">
                        <option value="0">Choose organiser...</option>
                        <option value="committee" data-phone="" <?= $committeeSelected ? 'selected' : '' ?>>Committee</option>
                        <?php foreach ($eligibleOrganisers as $userRow): ?>
                            <?php
                                $userId = (int)($userRow['id'] ?? 0);
                                $fullName = trim((string)(($userRow['first_name'] ?? '') . ' ' . ($userRow['last_name'] ?? '')));
                                $label = $fullName !== '' ? $fullName : (string)($userRow['email'] ?? ('User #' . $userId));
                                $roleLabel = ucfirst((string)($userRow['role'] ?? 'user'));
                                $selected = $selectedOrganiserUserId > 0 && $selectedOrganiserUserId === $userId;
                                if ($selected) {
                                    $hasSelectedOrganiser = true;
                                }
                            ?>
                            <option data-phone="<?php echo h(eventOrganiserPhone($pdo, $userId)); ?>" value="<?php echo $userId; ?>" <?php echo $selected ? 'selected' : ''; ?>>
                                <?php echo h($label . ' (' . $roleLabel . ')'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($legacyOrganiser !== '' && !$hasSelectedOrganiser): ?>
                        <div class="small text-muted mt-1">Current saved organiser: <?php echo h($legacyOrganiser); ?></div>
                    <?php endif; ?>
                </div>
                <div class="col-md-8" id="ride-emergency-controls">
                    <label class="form-label" for="emergency_phone">Ride Emergency Number</label>
                    <?php $emergencyUseOrganiser = $_SERVER['REQUEST_METHOD'] === 'POST' ? !empty($_POST['emergency_use_organiser']) : !empty($event['emergency_use_organiser'] ?? 1); ?>
                    <div class="d-flex flex-column flex-md-row align-items-md-center gap-2 gap-md-3">
                    <div class="form-check mb-0 flex-shrink-0"><input class="form-check-input" type="checkbox" name="emergency_use_organiser" id="emergency_use_organiser" value="1" <?php echo $emergencyUseOrganiser ? 'checked' : ''; ?>><label class="form-check-label" for="emergency_use_organiser">Use organiser’s number</label></div>
                    <div class="flex-grow-1">
                    <?php $emergencyPhoneError = ''; foreach ($alerts as $alert) { if (($alert['field'] ?? '') === 'emergency_phone') $emergencyPhoneError = $alert['message']; } ?>
                    <?php if ($emergencyPhoneError !== ''): ?><div class="text-danger small" id="emergency-phone-error"><?= h($emergencyPhoneError) ?></div><?php endif; ?>
                    <input type="tel" class="form-control <?= $emergencyPhoneError !== '' ? 'is-invalid' : '' ?>" <?= $emergencyPhoneError !== '' ? 'aria-invalid="true" aria-describedby="emergency-phone-error"' : '' ?> id="emergency_phone" name="emergency_phone" maxlength="60" value="<?php echo h((string)($_POST['emergency_phone'] ?? $event['emergency_phone'] ?? '')); ?>">
                    </div>
                    </div>
                    <div class="form-text" id="emergency-phone-help">Optional for now. Shown prominently on Rider Notes when supplied.</div>
                </div>
            </div>
        </div>

        <div class="section-card" id="event-details-section">
            <div class="section-title" id="event-details-title"><?php echo strtolower(trim((string)($selectedEventType['name'] ?? 'Ride'))) === 'ride' ? 'Event Notice' : 'Additional event details'; ?></div>
            <div class="section-sub" id="event-details-help">For rides, a short notice shown on the event list and event page, such as a date change. For other events, additional details shown on the event page.</div>
            <textarea class="form-control wysiwyg-field" rows="3" name="details_html"><?php echo h((string)($event['details_html'] ?? '')); ?></textarea>
        </div>

        <div class="section-card">
            <div class="section-title">Date &amp; Time</div>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <div class="section-sub mb-0">Schedule for the event</div>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="applyDateDefaults">Apply date defaults</button>
            </div>
            <div class="form-text mb-3">Uses the start date and current Settings defaults to replace all other schedule dates and times, including start time. Review, then Save.</div>
            <div class="small text-success mb-2" id="dateDefaultsStatus" role="status"></div>
            <div class="row g-3 align-items-start">
                <div class="col-sm-6 col-xxl-3">
                    <label class="form-label">Start date</label>
                    <input type="date" name="event_date" class="form-control" required value="<?php echo h($event['event_date']); ?>">
                </div>
                <div class="col-sm-6 col-xxl-3">
                    <label class="form-label">Start time</label>
                    <input type="time" step="900" min="00:00" name="start_time" class="form-control" value="<?php echo h($event['start_time']); ?>">
                </div>
                <div class="col-sm-6 col-xxl-3">
                    <label class="form-label">End date</label>
                    <input type="date" name="end_date" class="form-control" value="<?php echo h($event['end_date'] ?? $event['event_date']); ?>">
                </div>
                <div class="col-sm-6 col-xxl-3">
                    <label class="form-label">End time</label>
                    <input type="time" step="900" min="00:00" name="end_time" class="form-control" value="<?php echo h($event['end_time']); ?>">
                </div>
            </div>
            <div class="row g-3 mt-2 align-items-start">
                <div class="col-sm-6 col-xxl-3">
                    <label class="form-label">Members open date</label>
                    <input type="date" name="entry_open_date" class="form-control" value="<?php echo h($displayOpenDate); ?>">
                    <div class="small text-muted mt-1" id="openDateHint">Defaults to <?php echo (int)$eventSettings['event_member_open_weeks']; ?> weeks / previous <?php echo h($weekdayNames[(int)$eventSettings['event_member_open_weekday']]); ?>.</div>
                </div>
                <div class="col-sm-6 col-xxl-3">
                    <label class="form-label">Members open time</label>
                    <input type="time" step="900" min="00:00" name="entry_open_time" class="form-control" value="<?php echo h($displayOpenTime); ?>">
                </div>
                <div class="col-sm-6 col-xxl-3">
                    <label class="form-label">Non-members open date</label>
                    <input type="date" name="non_member_entry_open_date" class="form-control" value="<?php echo h($displayNonMemberOpenDate); ?>">
                    <div class="small text-muted mt-1" id="nonMemberOpenDateHint">Defaults to <?php echo (int)$eventSettings['event_non_member_open_weeks']; ?> weeks / previous <?php echo h($weekdayNames[(int)$eventSettings['event_non_member_open_weekday']]); ?>.</div>
                </div>
                <div class="col-sm-6 col-xxl-3">
                    <label class="form-label">Non-members open time</label>
                    <input type="time" step="900" min="00:00" name="non_member_entry_open_time" class="form-control" value="<?php echo h($displayNonMemberOpenTime); ?>">
                </div>
            </div>
            <div class="row g-3 mt-2 align-items-start">
                <div class="col-sm-6 col-xxl-3">
                    <label class="form-label">Entries close date</label>
                    <input type="date" name="entry_close_date" class="form-control" value="<?php echo h($displayCloseDate); ?>">
                    <div class="small text-muted mt-1" id="closeDateHint">Defaults to the previous <?php echo h($weekdayNames[(int)$eventSettings['event_entry_close_weekday']]); ?>.</div>
                </div>
                <div class="col-sm-6 col-xxl-3">
                    <label class="form-label">Entries close time</label>
                    <input type="time" step="900" min="00:00" name="entry_close_time" class="form-control" value="<?php echo h($displayCloseTime); ?>">
                </div>
                <div class="col-12 col-xxl-6 d-flex align-items-start"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="send_reminder_emails" id="send_reminder_emails" value="1" <?php echo !empty($event['send_reminder_emails']) ? 'checked' : ''; ?>><label class="form-check-label" for="send_reminder_emails">Send entry reminder emails</label><div class="form-text">Schedules emails when member entries open, non-member entries open, and 48 hours before entries close.</div></div></div>
            </div>
            <div class="row g-3 mt-2 align-items-start">
                <div class="col-sm-6 col-xxl-3"><label class="form-label">Reopen late entries date</label><input type="date" name="late_entry_open_date" class="form-control" value="<?php echo $displayLateEntryOpen ? h($displayLateEntryOpen->format('Y-m-d')) : ''; ?>"></div>
                <div class="col-sm-6 col-xxl-3"><label class="form-label">Reopen late entries time</label><input type="time" step="900" min="00:00" name="late_entry_open_time" class="form-control" value="<?php echo $displayLateEntryOpen ? h($displayLateEntryOpen->format('H:i')) : ''; ?>"><div class="form-text">Defaults to <?php echo (int)$eventSettings['event_late_entry_reopen_hours']; ?> hours after normal closing. Late entries must be enabled and places available.</div></div>
                <div class="col-sm-6 col-xxl-3"><label class="form-label">Late entries close date</label><input type="date" name="late_entry_close_date" class="form-control" value="<?php echo h($displayLateEntryCloseDate); ?>"></div>
                <div class="col-sm-6 col-xxl-3"><label class="form-label">Late close time</label><input type="time" step="900" min="00:00" name="late_entry_close_time" class="form-control" value="<?php echo h($displayLateEntryCloseTime); ?>"></div>
                <div class="col-sm-6 col-xxl-3"><label class="form-label">Late entry fee (£)</label><input type="number" min="0" step="0.01" name="late_entry_fee" class="form-control" value="<?php echo h((string)($event['late_entry_fee'] ?? $eventSettings['event_late_entry_fee'])); ?>"></div>
                <div class="col-sm-6 col-xxl-3"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="late_entries_enabled" id="late_entries_enabled" value="1" <?php echo !empty($event['late_entries_enabled']) ? 'checked' : ''; ?>><label class="form-check-label" for="late_entries_enabled">Allow late entries</label></div></div>
            </div>
        </div>

        <div class="section-card">
            <div class="section-title">Classes &amp; Pricing</div>
            <?php if($pricingLocked): ?><div class="alert alert-info">Pricing is locked while entries are open or recorded entries exist. These saved prices will not change when master rates change.<?php if (($event['form_profile']??'ride')==='attendees'): ?> To add another ticket, use <a href="#add-attendee-ticket">Add a new ticket</a> below.<?php endif; ?></div><?php else: ?><p class="small text-muted">Existing events keep their saved rates. Apply a template explicitly to load current prices before entries open.</p><?php endif; ?>
            <fieldset <?php echo $pricingLocked?'disabled':''; ?>>
            <div class="section-sub">Choose a pricing template, then enable the classes needed for this event. Ride rates and eligibility come from the master list. Applying a template replaces the current rows; later master edits do not affect this event.</div>

            <div class="row g-2 align-items-end mb-3">
                <div class="col-md-8 col-lg-7">
                    <label class="form-label mb-1" for="pricingSchemeSelect">Pricing template</label>
                    <div class="d-flex align-items-stretch gap-2">
                        <select class="form-select" id="pricingSchemeSelect">
                            <?php foreach ($pricingSchemeOptions as $scheme): ?>
                                <option value="<?php echo (int)$scheme['id']; ?>" data-event-type-ids="<?php echo h(json_encode($scheme['event_type_ids'])); ?>"><?php echo h($scheme['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button class="btn btn-outline-success text-nowrap" type="button" id="applyPricingSchemeBtn"><i class="fa-solid fa-table-list me-1"></i>Apply Template</button>
                    </div>
                    <div class="form-text" id="pricingSchemeHint">Only templates assigned to this event type are available.</div>
                </div>
            </div>

            <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                <div class="small text-muted">
                    <span class="fw-bold">Tip:</span> Non-ILDRA Member pricing is optional on member-price rows; blank uses the member rate. Changing the event type loads its default pricing template.
                </div>
                <button class="btn btn-sm btn-outline-secondary has-icon" type="button" id="addPricingRowBtn"><i class="fa-solid fa-plus btn-icon"></i><span class="btn-label">Add Row</span></button>
            </div>

            <div class="border rounded overflow-hidden">
                <div class="table-responsive">
                    <table class="pricing-table" id="pricingRowsTable" data-admin-table-static>
                        <thead>
                        <tr>
                            <th class="compact">On</th>
                            <th class="compact">Code</th>
                            <th class="compact">Ride type</th>
                            <th>Class name</th>
                            <th class="compact">£ Price</th>
                            <th class="compact">Member</th>
                            <th class="compact">£ Non-ILDRA Member</th>
                            <th class="compact">Rider eligibility</th>
                            <th class="compact"></th>
                        </tr>
                        </thead>
                        <tbody id="pricingRowsTbody">
                        <?php if (!$eventPricingRows): ?>
                            <tr><td colspan="9" class="row-muted small p-3">No pricing rows yet. Use “Add row” or select an event type with a default pricing scheme.</td></tr>
                        <?php else: ?>
                            <?php foreach (array_values($eventPricingRows) as $i => $row): ?>
                                <?php
                                $rowKey = ($row['id'] ?? 0) ? ('id' . (int)$row['id']) : ('r' . $i);
                                $enabledChecked = !empty($row['enabled']);
                                $memberChecked = !empty($row['is_member_price']);
                                $eligibility = in_array(($row['rider_eligibility'] ?? ''), ['all', 'junior', 'senior'], true) ? $row['rider_eligibility'] : (!empty($row['is_junior_ride']) ? 'junior' : 'senior');
                                $sortOrder = (int)($row['sort_order'] ?? (($i + 1) * 10));
                                ?>
                                <tr data-row-key="<?php echo h($rowKey); ?>">
                                    <td class="compact">
                                        <input type="hidden" name="event_row_enabled[<?php echo h($rowKey); ?>]" value="0">
                                        <input class="form-check-input" type="checkbox" value="1" name="event_row_enabled[<?php echo h($rowKey); ?>]" <?php echo $enabledChecked ? 'checked' : ''; ?> aria-label="Enabled">
                                    </td>
                                    <td class="compact">
                                        <input type="hidden" name="event_row_sort[<?php echo h($rowKey); ?>]" value="<?php echo h((string)$sortOrder); ?>">
                                        <input type="text" class="form-control form-control-sm code-input" name="event_row_class_code[<?php echo h($rowKey); ?>]" value="<?php echo h((string)($row['class_code'] ?? '')); ?>" placeholder="PR">
                                    </td>
                                    <td class="compact"><input type="text" class="form-control form-control-sm text-uppercase" name="event_row_class_group[<?php echo h($rowKey); ?>]" value="<?php echo h((string)($row['class_group'] ?? '')); ?>" placeholder="PR"></td>
                                    <td>
                                        <input type="text" class="form-control form-control-sm name-input" name="event_row_class_name[<?php echo h($rowKey); ?>]" value="<?php echo h((string)($row['class_name'] ?? '')); ?>" placeholder="Pleasure Ride">
                                    </td>
                                    <td class="compact">
                                        <input type="number" step="0.01" min="0" class="form-control form-control-sm price-input" name="event_row_price[<?php echo h($rowKey); ?>]" value="<?php echo h((string)($row['price'] ?? '0')); ?>">
                                    </td>
                                    <td class="compact">
                                        <input type="hidden" name="event_row_is_member_price[<?php echo h($rowKey); ?>]" value="0">
                                        <input class="form-check-input" type="checkbox" value="1" name="event_row_is_member_price[<?php echo h($rowKey); ?>]" <?php echo $memberChecked ? 'checked' : ''; ?> aria-label="Member price">
                                    </td>
                                    <td class="compact"><input type="number" step="0.01" min="0" class="form-control form-control-sm price-input" name="event_row_foreign_recognition_price[<?php echo h($rowKey); ?>]" value="<?php echo h((string)($row['foreign_recognition_price'] ?? '')); ?>" placeholder="£ ##.##"></td>
                                    <td class="compact">
                                        <select class="form-select form-select-sm" name="event_row_rider_eligibility[<?php echo h($rowKey); ?>]" aria-label="Rider eligibility"><option value="all" <?php echo $eligibility === 'all' ? 'selected' : ''; ?>>All</option><option value="junior" <?php echo $eligibility === 'junior' ? 'selected' : ''; ?>>Junior</option><option value="senior" <?php echo $eligibility === 'senior' ? 'selected' : ''; ?>>Senior</option></select>
                                    </td>
                                    <td class="compact">
                                        <button class="btn btn-sm btn-outline-danger remove-btn" type="button" data-remove-pricing-row>Remove</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            </fieldset>
        </div>

        <div class="section-card">
            <div class="section-title">Event limits</div>
            <div class="section-sub">Limit entries for this event</div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <div class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" id="capacity_enabled" name="capacity_enabled" value="1" <?php echo !empty($event['capacity_enabled']) ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="capacity_enabled">Limit total entries</label>
                </div>
                <input type="number" min="1" class="form-control" style="max-width: 120px;" id="capacity_limit" name="capacity_limit" value="<?php echo h((int)($event['capacity_limit'] ?? 50)); ?>" <?php echo empty($event['capacity_enabled']) ? 'disabled' : ''; ?>>
                <span class="text-muted small">spaces</span>
            </div>
            <div class="text-muted small mt-1">Leave limit off for unlimited capacity.</div>
        </div>

        <div class="section-card">
            <div class="section-title">Entry form builder</div>
            <div class="section-sub">Order controls the public entry form. <?php echo ($selectedEventType['form_profile'] ?? 'ride') === 'attendees' ? 'Booking contact and attendee list are required.' : 'Classes stay required.'; ?></div>
            <input type="hidden" name="entry_form_json" id="entry_form_json">
            <div class="d-flex flex-wrap gap-2 mb-3">
                <div class="input-group input-group-sm" style="max-width: 420px;">
                    <select class="form-select" id="addFormItemSelect">
                        <option value="" data-label="Add form item...">Add form item...</option>
                        <optgroup label="Form sections">
                            <?php if (($selectedEventType['form_profile'] ?? 'ride') === 'attendees'): ?>
                            <option value="block:attendee_list" data-label="Attendees">Attendees</option>
                            <?php else: ?>
                            <option value="block:rider_details" data-label="Rider details">Rider details</option>
                            <option value="block:horse_details" data-label="Horse details">Horse details</option>
                            <?php endif; ?>
                            <option value="block:contact" data-label="Contact info">Contact info</option>
                        </optgroup>
                        <optgroup label="Components">
                            <?php foreach ($entryComponentsAll as $comp): ?>
                                <option value="component:<?php echo (int)($comp['id'] ?? 0); ?>" data-label="<?php echo h($comp['name'] ?? 'Component'); ?> (<?php echo h($comp['type'] ?? ''); ?>)"><?php echo h($comp['name'] ?? 'Component'); ?> (<?php echo h($comp['type'] ?? ''); ?>)</option>
                            <?php endforeach; ?>
                        </optgroup>
                    </select>
                    <button class="btn btn-outline-secondary has-icon" type="button" id="addFormItemBtn"><i class="fa-solid fa-plus btn-icon"></i><span class="btn-label">Add</span></button>
                </div>
            </div>
            <div id="entryFormList" class="list-group"></div>
            <?php if (($selectedEventType['form_profile']??'ride')==='attendees'): ?><p class="form-text mt-2">For each attendee menu component, keep all tickets or select the ticket types that should see it. No selected tickets means the menu is hidden. Use unique ticket codes/names so links survive pricing updates and event copies.</p><?php endif; ?>
        </div>

        <div class="section-card">
            <div class="section-title">Description</div>
            <textarea name="description" class="form-control wysiwyg-field" rows="4"><?php echo h($event['description'] ?? ''); ?></textarea>
            <div class="form-text">This content describes this ride and appears first in the calendar description.<br>
                Information shared by all rides at this venue should be entered under Venue. It appears below this description on the calendar.</div>
        </div>

        <div class="section-card">
            <div class="section-title">Status</div>
            <select name="status" class="form-select" style="max-width: 240px;">
                <option value="draft" <?php echo ($event['status'] === 'draft') ? 'selected' : ''; ?>>Draft</option>
                <option value="published" <?php echo ($event['status'] === 'published') ? 'selected' : ''; ?>>Published</option>
            </select>
        </div>

        <div class="fixed-actions d-flex gap-2">
            <button class="btn btn-success has-icon"><i class="fa-solid fa-floppy-disk btn-icon"></i><span class="btn-label">Save</span></button>
            <a class="btn btn-outline-secondary has-icon" href="events.php"><i class="fa-solid fa-xmark btn-icon"></i><span class="btn-label">Cancel</span></a>
        </div>
    </form>
    <?php include __DIR__.'/../views/admin_add_attendee_ticket.php'; ?>
</div>

<div class="modal fade" id="eventTypeChangeModal" tabindex="-1" aria-labelledby="eventTypeChangeModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="eventTypeChangeModalLabel">Change event type?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>Changing to <strong id="eventTypeChangeName"></strong> will replace the current classes and prices with that event type’s default pricing scheme.</p>
                <p>Any unsaved changes in the Classes &amp; Pricing section will be lost.</p>
                <div class="alert alert-warning mb-0" role="alert">
                    <strong>Remember to save:</strong> after applying this change, click <strong>Save</strong> at the bottom of the event record to make it permanent.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep Current Type</button>
                <button type="button" class="btn btn-success" id="confirmEventTypeChange">Apply Event Type</button>
            </div>
        </div>
    </div>
</div>

<script src="<?php echo h($siteBase); ?>/assets/attendee_ticket_admin.js?v=<?php echo filemtime(__DIR__.'/../assets/attendee_ticket_admin.js'); ?>"></script>
<script>
    (function() {
        const organiserSelect = document.querySelector('select[name="organiser_user_id"]');
        const emergencyCheck = document.getElementById('emergency_use_organiser');
        const emergencyInput = document.getElementById('emergency_phone');
        const emergencyType = document.querySelector('select[name="event_type_id"]');
        let manualEmergencyPhone = emergencyInput.value;
        const syncEmergencyPhone = () => {
            const isRide = (emergencyType?.selectedOptions[0]?.textContent || '').trim().toLowerCase() === 'ride';
            const phone = organiserSelect?.selectedOptions[0]?.dataset.phone || '';
            const usable = /^\+?[0-9 ()-]*[0-9][0-9 ()-]*$/.test(phone) && phone.length <= 60;
            document.getElementById('ride-emergency-controls').hidden = !isRide;
            emergencyCheck.disabled = !isRide || !usable;
            if (!usable) emergencyCheck.checked = false;
            emergencyInput.disabled = !isRide || emergencyCheck.checked;
            emergencyInput.required = false;
            emergencyInput.value = emergencyCheck.checked ? phone : manualEmergencyPhone;
            document.getElementById('emergency-phone-help').textContent = usable
                ? 'Shown prominently on Rider Notes. Organiser’s number: ' + phone
                : 'Optional for now. Add a Ride Emergency Number before preparing Rider Notes.';
        };
        emergencyInput.addEventListener('input', () => { manualEmergencyPhone = emergencyInput.value; });
        emergencyCheck.addEventListener('change', syncEmergencyPhone);
        organiserSelect.addEventListener('change', () => {
            if (manualEmergencyPhone.trim() === '') emergencyCheck.checked = true;
            syncEmergencyPhone();
        });
        emergencyType.addEventListener('change', syncEmergencyPhone);
        syncEmergencyPhone();
        const startDate = document.querySelector('input[name="event_date"]');
        const openDate = document.querySelector('input[name="entry_open_date"]');
        const nonMemberOpenDate = document.querySelector('input[name="non_member_entry_open_date"]');
        const closeDate = document.querySelector('input[name="entry_close_date"]');
        const openHint = document.getElementById('openDateHint');
        const nonMemberOpenHint = document.getElementById('nonMemberOpenDateHint');
        const closeHint = document.getElementById('closeDateHint');
        const capacityToggle = document.getElementById('capacity_enabled');
        const capacityInput = document.getElementById('capacity_limit');
        const venueSelect = document.getElementById('venue_id');
        const venueNameInput = document.getElementById('venue_name_input');
        const titleInput = document.getElementById('event_title_input');
        const isNewEvent = <?php echo $eventId > 0 ? 'false' : 'true'; ?>;
        const endDate = document.querySelector('input[name="end_date"]');
        const startTime = document.querySelector('input[name="start_time"]');
        const endTime = document.querySelector('input[name="end_time"]');
        const openTime = document.querySelector('input[name="entry_open_time"]');
        const nonMemberOpenTime = document.querySelector('input[name="non_member_entry_open_time"]');
        const closeTime = document.querySelector('input[name="entry_close_time"]');
        const lateCloseDate = document.querySelector('input[name="late_entry_close_date"]');
        const lateCloseTime = document.querySelector('input[name="late_entry_close_time"]');
        const eventDefaults = <?php echo json_encode([
            'startTime' => (string)$eventSettings['event_default_start_time'],
            'endDays' => (int)$eventSettings['event_default_end_days'],
            'endTime' => (string)$eventSettings['event_default_end_time'],
            'memberOpenWeeks' => (int)$eventSettings['event_member_open_weeks'],
            'memberOpenWeekday' => (int)$eventSettings['event_member_open_weekday'],
            'memberOpenTime' => (string)$eventSettings['event_member_open_time'],
            'nonMemberOpenWeeks' => (int)$eventSettings['event_non_member_open_weeks'],
            'nonMemberOpenWeekday' => (int)$eventSettings['event_non_member_open_weekday'],
            'nonMemberOpenTime' => (string)$eventSettings['event_non_member_open_time'],
            'closeWeeks' => (int)$eventSettings['event_entry_close_weeks'],
            'closeWeekday' => (int)$eventSettings['event_entry_close_weekday'],
            'closeTime' => (string)$eventSettings['event_entry_close_time'],
            'lateCloseDays' => (int)$eventSettings['event_late_entry_close_days'],
            'lateCloseTime' => (string)$eventSettings['event_late_entry_close_time'],
        ], JSON_UNESCAPED_SLASHES); ?>;
        if (venueSelect && venueNameInput) {
            let lastAutoTitle = '';
            const syncVenueName = () => {
                const opt = venueSelect.options[venueSelect.selectedIndex];
                const name = opt ? opt.getAttribute('data-name') : '';
                venueNameInput.value = (venueSelect.value !== '0' && name) ? name : '';
                if (isNewEvent && titleInput && name) {
                    const currentTitle = titleInput.value.trim();
                    if (currentTitle === '' || currentTitle === lastAutoTitle) {
                        titleInput.value = name;
                        lastAutoTitle = name;
                    }
                }
            };
            venueSelect.addEventListener('change', syncVenueName);
            syncVenueName();
        }

        const pad = (n) => String(n).padStart(2, '0');
        const formatDate = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
        const plusDays = (dateStr, days) => {
            if (!dateStr) return '';
            const dt = new Date(dateStr + 'T12:00:00');
            if (Number.isNaN(dt.getTime())) return '';
            dt.setDate(dt.getDate() + days);
            return formatDate(dt);
        };
        const previousWeekday = (dateStr, weekday, weeks) => {
            if (!dateStr) return '';
            const dt = new Date(dateStr + 'T12:00:00');
            if (Number.isNaN(dt.getTime())) return '';
            let daysBack = (dt.getDay() - weekday + 7) % 7;
            if (daysBack === 0) daysBack = 7;
            daysBack += Math.max(0, weeks - 1) * 7;
            dt.setDate(dt.getDate() - daysBack);
            return formatDate(dt);
        };
        // Native date pickers can report input before change (including on iPad).
        // Keep generated dates in step while leaving manual overrides alone.
        const generatedDates = new Map();
        const setDefaultDate = (field, value, force = false) => {
            if (field && (force || !field.value || field.value === generatedDates.get(field))) {
                field.value = value;
                generatedDates.set(field, value);
            }
        };
        const applyNewEventDefaults = (force = false) => {
            if ((!isNewEvent && !force) || !startDate || !startDate.value) {
                return;
            }
            const start = new Date(startDate.value + 'T12:00:00');
            if (Number.isNaN(start.getTime())) {
                return;
            }
            setDefaultDate(endDate, plusDays(startDate.value, eventDefaults.endDays), force);
            if (startTime && (force || !startTime.value)) {
                startTime.value = eventDefaults.startTime;
            }
            if (endTime && (force || !endTime.value)) {
                endTime.value = eventDefaults.endTime;
            }
            setDefaultDate(openDate, previousWeekday(startDate.value, eventDefaults.memberOpenWeekday, eventDefaults.memberOpenWeeks), force);
            if (openTime && (force || !openTime.value || openTime.value === '00:00')) {
                openTime.value = eventDefaults.memberOpenTime;
            }
            setDefaultDate(nonMemberOpenDate, previousWeekday(startDate.value, eventDefaults.nonMemberOpenWeekday, eventDefaults.nonMemberOpenWeeks), force);
            if (nonMemberOpenTime && (force || !nonMemberOpenTime.value || nonMemberOpenTime.value === '00:00')) {
                nonMemberOpenTime.value = eventDefaults.nonMemberOpenTime;
            }
            setDefaultDate(lateCloseDate, plusDays(startDate.value, -eventDefaults.lateCloseDays), force);
            if (lateCloseTime && (force || !lateCloseTime.value)) lateCloseTime.value = eventDefaults.lateCloseTime;
            setDefaultDate(closeDate, previousWeekday(startDate.value, eventDefaults.closeWeekday, eventDefaults.closeWeeks), force);
            if (closeTime && (force || !closeTime.value)) {
                closeTime.value = eventDefaults.closeTime;
            }
        };
        if (startDate) {
            startDate.addEventListener('input', () => applyNewEventDefaults());
            startDate.addEventListener('change', () => applyNewEventDefaults());
            startDate.addEventListener('blur', () => {
                applyNewEventDefaults();
                updateHints();
            });
        }

        const describeDiff = (targetDateStr, refDateStr, defaultLabel) => {
            if (!targetDateStr || !refDateStr) return defaultLabel;
            const target = new Date(targetDateStr);
            const ref = new Date(refDateStr);
            if (Number.isNaN(target.getTime()) || Number.isNaN(ref.getTime())) return defaultLabel;
            const diffMs = target.getTime() - ref.getTime();
            const diffDays = Math.round(diffMs / (1000 * 60 * 60 * 24));
            const dayLabel = (n) => (Math.abs(n) === 1 ? 'day' : 'days');
            if (diffDays === 0) return 'Same day as start';
            if (diffDays < 0) return `${Math.abs(diffDays)} ${dayLabel(diffDays)} before start`;
            return `${diffDays} ${dayLabel(diffDays)} after start`;
        };

        const updateHints = () => {
            const startVal = startDate?.value;
            if (openHint && openDate) {
                openHint.textContent = describeDiff(openDate.value, startVal, 'Calculated from the managed member opening rule.');
            }
            if (nonMemberOpenHint && nonMemberOpenDate) {
                nonMemberOpenHint.textContent = describeDiff(nonMemberOpenDate.value, startVal, 'Calculated from the managed non-member opening rule.');
            }
            if (closeHint && closeDate) {
                closeHint.textContent = describeDiff(closeDate.value, startVal, 'Calculated from the managed closing rule.');
            }
        };

        if (openDate) {
            const syncNonMemberOpen = () => {
                if (nonMemberOpenDate && openDate.value && !nonMemberOpenDate.value) {
                    nonMemberOpenDate.value = startDate?.value ? previousWeekday(startDate.value, eventDefaults.nonMemberOpenWeekday, eventDefaults.nonMemberOpenWeeks) : '';
                }
                if (nonMemberOpenTime && (!nonMemberOpenTime.value || nonMemberOpenTime.value === '00:00')) {
                    nonMemberOpenTime.value = eventDefaults.nonMemberOpenTime;
                }
            };
            openDate.addEventListener('change', syncNonMemberOpen);
            openTime?.addEventListener('change', syncNonMemberOpen);
        }

        [startDate, openDate, nonMemberOpenDate, closeDate].forEach((el) => {
            el?.addEventListener('input', updateHints);
            el?.addEventListener('change', updateHints);
        });
        document.getElementById('applyDateDefaults').addEventListener('click', () => {
            if (!startDate.value || !startDate.checkValidity()) {
                startDate.reportValidity();
                return;
            }
            applyNewEventDefaults(true);
            document.dispatchEvent(new Event('event:reset-date-defaults'));
            updateHints();
            document.getElementById('dateDefaultsStatus').textContent = 'Date and time defaults applied. Review the schedule, then Save.';
        });
        applyNewEventDefaults();
        updateHints();

        // Capacity toggle
        if (capacityToggle && capacityInput) {
            const syncCapacity = () => {
                capacityInput.disabled = !capacityToggle.checked;
            };
            capacityToggle.addEventListener('change', syncCapacity);
            syncCapacity();
        }

        // Pricing rows editor (per-event copy of a pricing scheme)
        const defaultPricingRowsByType = <?php echo json_encode($defaultPricingRowsByType, JSON_UNESCAPED_UNICODE); ?>;
        const defaultPricingSchemeIdsByType = <?php echo json_encode($defaultPricingSchemeIdsByType, JSON_UNESCAPED_UNICODE); ?>;
        const pricingSchemes = <?php echo json_encode($pricingSchemeOptions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
        const eventTypeSelect = document.querySelector('select[name="event_type_id"]');
        const eventDetailsSection = document.getElementById('event-details-section');
        const syncEventDetailsVisibility = () => {
            if (!eventTypeSelect || !eventDetailsSection) return;
            const isRide = (eventTypeSelect.selectedOptions[0]?.textContent || '').trim().toLowerCase() === 'ride';
            document.getElementById('event-details-title').textContent = isRide ? 'Event Notice' : 'Additional event details';
        };
        syncEventDetailsVisibility();
        const pricingTbody = document.getElementById('pricingRowsTbody');
        const addPricingRowBtn = document.getElementById('addPricingRowBtn');
        const pricingSchemeSelect = document.getElementById('pricingSchemeSelect');
        const applyPricingSchemeBtn = document.getElementById('applyPricingSchemeBtn');
        const pricingSchemeHint = document.getElementById('pricingSchemeHint');
        const pricingRowsReplaced = document.getElementById('pricingRowsReplaced');
        let pricingRowCounter = 0;

        const normalizePrice = (value) => {
            const raw = String(value ?? '').trim().replace(/[^0-9.]/g, '');
            const num = Number.parseFloat(raw);
            if (!Number.isFinite(num) || num < 0) return '0';
            return num.toFixed(2);
        };

        const createPricingRow = (rowKey, row) => {
            const tr = document.createElement('tr');
            tr.dataset.rowKey = rowKey;
            const sortOrder = Number((row && row.sort_order) ?? 0) || 0;
            const classCode = String((row && row.class_code) ?? '');
            const classGroup = String((row && row.class_group) ?? '');
            const className = String((row && row.class_name) ?? '');
            const price = normalizePrice((row && row.price) ?? '0');
            const foreignPrice = (row && row.foreign_recognition_price) == null || String(row.foreign_recognition_price).trim() === '' ? '' : normalizePrice(row.foreign_recognition_price);
            const enabled = (row && row.enabled) !== 0 && (row && row.enabled) !== '0';
            const isMemberPrice = (row && row.is_member_price) === 1 || (row && row.is_member_price) === '1' || (row && row.is_member_price) === true;
            const eligibility = ['all', 'junior', 'senior'].includes(String((row && row.rider_eligibility) ?? '')) ? row.rider_eligibility : ((row && row.is_junior_ride) ? 'junior' : 'all');

            tr.innerHTML = `
                <td class="compact">
                    <input type="hidden" name="event_row_enabled[${rowKey}]" value="0">
                    <input class="form-check-input" type="checkbox" value="1" name="event_row_enabled[${rowKey}]" ${enabled ? 'checked' : ''} aria-label="Enabled">
                </td>
                <td class="compact">
                    <input type="hidden" name="event_row_sort[${rowKey}]" value="${sortOrder}">
                    <input type="text" class="form-control form-control-sm code-input" name="event_row_class_code[${rowKey}]" value="${classCode.replace(/\"/g, '&quot;')}" placeholder="PR">
                </td>
                <td class="compact"><input type="text" class="form-control form-control-sm text-uppercase" name="event_row_class_group[${rowKey}]" value="${classGroup.replace(/"/g, '&quot;')}" placeholder="PR"></td>
                <td>
                    <input type="text" class="form-control form-control-sm name-input" name="event_row_class_name[${rowKey}]" value="${className.replace(/\"/g, '&quot;')}" placeholder="Pleasure Ride">
                </td>
                <td class="compact">
                    <input type="number" step="0.01" min="0" class="form-control form-control-sm price-input" name="event_row_price[${rowKey}]" value="${price}">
                </td>
                <td class="compact">
                    <input type="hidden" name="event_row_is_member_price[${rowKey}]" value="0">
                    <input class="form-check-input" type="checkbox" value="1" name="event_row_is_member_price[${rowKey}]" ${isMemberPrice ? 'checked' : ''} aria-label="Member price">
                </td>
                <td class="compact"><input type="number" step="0.01" min="0" class="form-control form-control-sm price-input" name="event_row_foreign_recognition_price[${rowKey}]" value="${foreignPrice}" placeholder="£ ##.##"></td>
                <td class="compact">
                    <select class="form-select form-select-sm" name="event_row_rider_eligibility[${rowKey}]" aria-label="Rider eligibility"><option value="all" ${eligibility === 'all' ? 'selected' : ''}>All</option><option value="junior" ${eligibility === 'junior' ? 'selected' : ''}>Junior</option><option value="senior" ${eligibility === 'senior' ? 'selected' : ''}>Senior</option></select>
                </td>
                <td class="compact">
                    <button class="btn btn-sm btn-outline-danger remove-btn" type="button" data-remove-pricing-row>Remove</button>
                </td>
            `;
            return tr;
        };

        const renderPricingRows = (rows) => {
            if (!pricingTbody) return;
            pricingTbody.innerHTML = '';
            if (!rows || rows.length === 0) {
                const empty = document.createElement('tr');
                empty.innerHTML = `<td colspan="9" class="row-muted small p-3">No pricing rows yet. Use “Add row” or select an event type with a default pricing scheme.</td>`;
                pricingTbody.appendChild(empty);
                return;
            }
            rows.forEach((row, idx) => {
                const rowKey = `n${Date.now()}_${pricingRowCounter++}_${idx}`;
                const sortOrder = Number(row.sort_order ?? (idx + 1) * 10) || ((idx + 1) * 10);
                pricingTbody.appendChild(createPricingRow(rowKey, { ...row, sort_order: sortOrder }));
            });
        };

        const pricingSchemeForId = (id) => pricingSchemes.find((scheme) => String(scheme.id) === String(id));
        const refreshPricingSchemeChoices = (preferredId = '') => {
            if (!pricingSchemeSelect || !eventTypeSelect) return;
            const eventTypeId = String(eventTypeSelect.value || '');
            const defaultId = String(defaultPricingSchemeIdsByType[eventTypeId] || defaultPricingSchemeIdsByType[Number(eventTypeId)] || '');
            let available = 0;
            Array.from(pricingSchemeSelect.options).forEach((option) => {
                const scheme = pricingSchemeForId(option.value);
                const isAvailable = !!scheme && (scheme.event_type_ids || []).map(String).includes(eventTypeId);
                option.hidden = !isAvailable;
                option.disabled = !isAvailable;
                if (isAvailable) available += 1;
            });
            const requested = String(preferredId || '');
            const selectedIsAvailable = pricingSchemeForId(requested)?.event_type_ids?.map(String).includes(eventTypeId);
            pricingSchemeSelect.value = selectedIsAvailable ? requested : defaultId;
            if (!pricingSchemeSelect.value || pricingSchemeSelect.selectedOptions[0]?.disabled) {
                const firstAvailable = Array.from(pricingSchemeSelect.options).find((option) => !option.disabled);
                pricingSchemeSelect.value = firstAvailable ? firstAvailable.value : '';
            }
            pricingSchemeSelect.disabled = available === 0;
            if (applyPricingSchemeBtn) applyPricingSchemeBtn.disabled = available === 0;
            if (pricingSchemeHint) pricingSchemeHint.textContent = available
                ? 'Applying a template replaces the rows below. Save the event to keep the new pricing.'
                : 'No pricing templates are assigned to this event type.';
        };

        if (pricingSchemeSelect && applyPricingSchemeBtn && pricingTbody) {
            applyPricingSchemeBtn.addEventListener('click', async () => {
                const scheme = pricingSchemeForId(pricingSchemeSelect.value);
                if (!scheme) return;
                const hasRows = Array.from(pricingTbody.querySelectorAll('tr')).some((row) => !row.querySelector('td[colspan="9"]'));
                if (hasRows && !await window.adminConfirm({
                    title: 'Apply pricing template?',
                    message: `Apply “${scheme.name}”? This will replace the current classes and prices.`,
                    button: 'Apply template'
                })) return;
                renderPricingRows(scheme.rows || []);
                if (pricingRowsReplaced) pricingRowsReplaced.value = '1';
                document.getElementById('appliedPricingSchemeId').value = scheme.id;
            });
        }

        refreshPricingSchemeChoices();

        if (pricingTbody) {
            pricingTbody.addEventListener('click', (e) => {
                const target = e.target;
                const btn = target && target.closest ? target.closest('[data-remove-pricing-row]') : null;
                if (!btn) return;
                const row = btn.closest('tr');
                if (row) {
                    row.remove();
                }
                if (pricingTbody.querySelectorAll('tr').length === 0) {
                    renderPricingRows([]);
                }
            });
        }

        if (addPricingRowBtn && pricingTbody) {
            addPricingRowBtn.addEventListener('click', () => {
                if (pricingTbody.querySelector('td[colspan="9"]')) {
                    pricingTbody.innerHTML = '';
                }
                const rowKey = `n${Date.now()}_${pricingRowCounter++}`;
                const existing = pricingTbody.querySelectorAll('tr').length;
                const row = createPricingRow(rowKey, {
                    sort_order: (existing + 1) * 10,
                    class_code: '',
                    class_group: '',
                    class_name: '',
                    price: '0.00',
                    foreign_recognition_price: '',
                    is_member_price: 0,
                    is_junior_ride: 0,
                    enabled: 1,
                });
                pricingTbody.appendChild(row);
                const nameInput = row.querySelector('input[name^="event_row_class_name"]');
                if (nameInput && nameInput.focus) {
                    nameInput.focus();
                }
            });
        }

        // UX: event type change resets pricing to default scheme for that type (matches server-side behaviour on save).
        if (eventTypeSelect && pricingTbody) {
            let lastEventTypeId = String(eventTypeSelect.value || '');
            let pendingEventTypeId = '';
            const eventTypeChangeModalEl = document.getElementById('eventTypeChangeModal');
            const eventTypeChangeName = document.getElementById('eventTypeChangeName');
            const confirmEventTypeChange = document.getElementById('confirmEventTypeChange');
            let eventTypeChangeModal = null;
            const getEventTypeChangeModal = () => {
                if (!eventTypeChangeModal && eventTypeChangeModalEl && window.bootstrap) {
                    eventTypeChangeModal = new window.bootstrap.Modal(eventTypeChangeModalEl);
                }
                return eventTypeChangeModal;
            };

            eventTypeSelect.addEventListener('change', () => {
                const nextTypeId = String(eventTypeSelect.value || '');
                if (nextTypeId === lastEventTypeId) return;
                const nextTypeName = eventTypeSelect.selectedOptions[0]?.textContent?.trim() || 'the selected event type';

                pendingEventTypeId = nextTypeId;
                eventTypeSelect.value = lastEventTypeId;
                syncEventDetailsVisibility();
                if (eventTypeChangeName) eventTypeChangeName.textContent = nextTypeName;
                getEventTypeChangeModal()?.show();
            });

            confirmEventTypeChange?.addEventListener('click', () => {
                if (!pendingEventTypeId) return;
                lastEventTypeId = pendingEventTypeId;
                eventTypeSelect.value = lastEventTypeId;
                syncEventDetailsVisibility();
                const rows = defaultPricingRowsByType[lastEventTypeId] || defaultPricingRowsByType[Number(lastEventTypeId)] || [];
                renderPricingRows(rows);
                if (pricingRowsReplaced) pricingRowsReplaced.value = '1';
                refreshPricingSchemeChoices(defaultPricingSchemeIdsByType[lastEventTypeId] || defaultPricingSchemeIdsByType[Number(lastEventTypeId)] || '');
                document.getElementById('appliedPricingSchemeId').value=defaultPricingSchemeIdsByType[lastEventTypeId] || 0;
                pendingEventTypeId = '';
                getEventTypeChangeModal()?.hide();
            });

            eventTypeChangeModalEl?.addEventListener('hidden.bs.modal', () => {
                pendingEventTypeId = '';
                eventTypeSelect.value = lastEventTypeId;
                syncEventDetailsVisibility();
            });
        }

        // Entry form builder
        const entryFormList = document.getElementById('entryFormList');
        const addFormItemSelect = document.getElementById('addFormItemSelect');
        const addFormItemBtn = document.getElementById('addFormItemBtn');
        const entryFormHidden = document.getElementById('entry_form_json');
        const formEl = document.querySelector('form');
        const components = <?php echo json_encode(array_values($entryComponentsAll), JSON_UNESCAPED_UNICODE); ?>;
        const componentMap = new Map(components.map((c) => [String(c.id), c]));
        const requiresClasses = <?php echo ($selectedEventType['form_profile'] ?? 'ride') === 'ride' ? 'true' : 'false'; ?>;
        let entryForm = <?php echo json_encode($entryFormConfig, JSON_UNESCAPED_UNICODE); ?>;

        const ensureClassesBlock = () => {
            if (!requiresClasses) return;
            const hasClasses = entryForm.some((b) => b.type === 'classes');
            if (!hasClasses) {
                entryForm.unshift({ type: 'classes', label: 'Classes', enabled: true });
            }
        };

        const updateOptionStates = () => {
            if (!addFormItemSelect) return;
            Array.from(addFormItemSelect.options).forEach((opt) => {
                const baseLabel = opt.dataset.label || opt.textContent;
                opt.textContent = baseLabel;
                opt.disabled = false;
                if (!opt.value) return;
                const [kind, id] = opt.value.split(':');
                if (kind === 'block') {
                    const exists = entryForm.some((b) => b.type === id);
                    if (exists) {
                        opt.textContent = `${baseLabel} (added)`;
                        opt.disabled = true;
                    }
                } else if (kind === 'component') {
                    const exists = entryForm.some((b) => b.type === 'component' && String(b.component_id) === id);
                    if (exists) {
                        opt.textContent = `${baseLabel} (added)`;
                        opt.disabled = true;
                    }
                }
            });
            addFormItemSelect.value = '';
        };

        const syncHidden = () => {
            ensureClassesBlock();
            entryFormHidden.value = JSON.stringify(entryForm);
        };

        const render = () => {
            ensureClassesBlock();
            entryFormList.innerHTML = '';
            entryForm.forEach((block, idx) => {
                const item = document.createElement('div');
                item.className = 'list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2';
                item.dataset.index = idx;
                const labelText = block.type === 'component'
                    ? (componentMap.get(String(block.component_id))?.name || block.label || 'Component')
                    : (block.label || block.type);
                const typeText = block.type === 'component'
                    ? `Component #${block.component_id}`
                    : block.type.replace('_', ' ');
                item.innerHTML = `
                    <div>
                        <div class="fw-semibold">${labelText}</div>
                        <div class="text-muted small">${typeText}</div>
                    </div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <div class="form-check mb-0">
                            <input class="form-check-input toggle-enabled" type="checkbox" ${(requiresClasses && block.type === 'classes') ? 'checked disabled' : (block.enabled !== false ? 'checked' : '')}>
                            <label class="form-check-label">Enabled</label>
                        </div>
                        <div class="btn-group btn-group-sm" role="group">
                            <button type="button" class="btn btn-outline-secondary move-up"${idx === 0 ? ' disabled' : ''}>↑</button>
                            <button type="button" class="btn btn-outline-secondary move-down"${idx === entryForm.length - 1 ? ' disabled' : ''}>↓</button>
                        </div>
                        ${(requiresClasses && block.type === 'classes') ? '' : '<button type="button" class="btn btn-outline-danger btn-sm remove-block">Remove</button>'}
                    </div>
                `;
                if (!requiresClasses && block.type === 'component' && componentMap.get(String(block.component_id))?.component_scope === 'attendee') {
                    window.renderAttendeeTicketRules(item, block, syncHidden);
                }
                entryFormList.appendChild(item);
            });
            syncHidden();
            updateOptionStates();
        };

        const ticketPricingBody = document.getElementById('pricingRowsTbody');
        ticketPricingBody?.addEventListener('input', event => {
            if (event.target.matches('[name^="event_row_class_name["], [name^="event_row_class_code["]')) render();
        });
        ticketPricingBody?.addEventListener('change', event => {
            if (event.target.matches('[name^="event_row_enabled["]')) render();
        });
        if (ticketPricingBody && !requiresClasses) new MutationObserver(() => render()).observe(ticketPricingBody, {childList:true});

        const addBlock = (type, data = {}) => {
            entryForm.push({ type, enabled: true, ...data });
            render();
        };

        entryFormList?.addEventListener('click', (e) => {
            const item = e.target.closest('.list-group-item');
            if (!item) return;
            const idx = parseInt(item.dataset.index, 10);
            if (e.target.classList.contains('move-up') && idx > 0) {
                [entryForm[idx - 1], entryForm[idx]] = [entryForm[idx], entryForm[idx - 1]];
                render();
            }
            if (e.target.classList.contains('move-down') && idx < entryForm.length - 1) {
                [entryForm[idx + 1], entryForm[idx]] = [entryForm[idx], entryForm[idx + 1]];
                render();
            }
            if (e.target.classList.contains('remove-block')) {
                entryForm.splice(idx, 1);
                render();
            }
        });

        entryFormList?.addEventListener('change', (e) => {
            const item = e.target.closest('.list-group-item');
            if (!item) return;
            const idx = parseInt(item.dataset.index, 10);
            if (e.target.classList.contains('toggle-enabled')) {
                entryForm[idx].enabled = e.target.checked;
                syncHidden();
            }
        });

        const handleAddSelection = () => {
            const val = addFormItemSelect?.value || '';
            if (!val) return;
            if (val.startsWith('block:')) {
                addBlock(val.replace('block:', ''));
            } else if (val.startsWith('component:')) {
                const id = val.replace('component:', '');
                const comp = componentMap.get(id);
                if (!comp) return;
                addBlock('component', { component_id: parseInt(id, 10), label: comp.name });
            }
            addFormItemSelect.value = '';
        };

        addFormItemBtn?.addEventListener('click', handleAddSelection);
        addFormItemSelect?.addEventListener('change', handleAddSelection);

        formEl?.addEventListener('submit', () => {
            syncHidden();
        });

        render();
    })();
</script>
<?php if ($eventId && $eventImageBatch): ?>
<div class="card-soft p-4 mt-4">
    <h6 class="mb-1">Event image</h6>
<?php if(oldLibraryEnabled($pdo)): ?><p><a class="btn btn-outline-primary" href="old_image_library.php?target=event&amp;event_id=<?php echo $eventId; ?>">Choose from Old Library</a><span class="d-block small text-muted mt-1">Save your changes before opening the library.</span></p><?php endif; ?>
    <p class="small text-muted">Upload any orientation. The first non-archived image by gallery order is used on the event page; additional images are retained in the gallery.</p>
    <form method="post" enctype="multipart/form-data" class="mb-4">
        <input type="hidden" name="action" value="upload_event_images">
        <input class="form-control" type="file" name="images[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple required>
        <div class="form-text">Creates xs (150px), sm (300px) and lg (1200px) versions.</div>
        <button class="btn btn-outline-success mt-3">Upload Image</button>
    </form>
    <?php if ($eventImages): ?>
    <form method="post"><input type="hidden" name="action" value="save_event_gallery">
        <div class="table-responsive"><table class="table align-middle" data-admin-inline-reorder><thead><tr><th>Preview</th><th>Order</th><th>Title / alternative text / caption</th><th>Archived</th><th>Delete</th></tr></thead><tbody>
        <?php foreach ($eventImages as $image): ?><tr data-order-id="<?php echo (int)$image['id']; ?>"><td><img class="rounded border" style="width:120px;height:90px;object-fit:cover" src="<?php echo h(mediaBatchImageUrl($eventImageBatch,$image,'xs')); ?>" alt=""></td><td><input class="form-control" style="width:90px" data-display-order type="number" name="image[<?php echo (int)$image['id']; ?>][display_order]" value="<?php echo (int)$image['display_order']; ?>"></td><td><input class="form-control form-control-sm mb-1" name="image[<?php echo (int)$image['id']; ?>][title]" value="<?php echo h($image['title']??''); ?>" placeholder="Title"><input class="form-control form-control-sm mb-1" name="image[<?php echo (int)$image['id']; ?>][alt_text]" value="<?php echo h($image['alt_text']??''); ?>" placeholder="Alternative text"><textarea class="form-control form-control-sm" rows="2" name="image[<?php echo (int)$image['id']; ?>][caption]" placeholder="Caption"><?php echo h($image['caption']??''); ?></textarea></td><td><input type="checkbox" name="image[<?php echo (int)$image['id']; ?>][archived]" value="1" <?php echo !empty($image['archived'])?'checked':''; ?>></td><td><?= admin_image_delete_button($eventImageBatch, $image) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><button class="btn btn-success">Save Gallery</button>
    </form><?= admin_image_delete_forms($eventImageBatch, $eventImages, ['event_id'=>$eventId], 'delete_event_image') ?><?php endif; ?>
</div>
<?php endif; ?>
<?php render_tinymce_bootstrap(); ?>
<script>
if (window.tinymce) {
    tinymce.init(window.ildraTinyMceConfig({selector:'textarea.wysiwyg-field:not([name="details_html"])'}));
    const noticeIsRide = () => (document.querySelector('select[name="event_type_id"]')?.selectedOptions[0]?.textContent || '').trim().toLowerCase() === 'ride';
    tinymce.init(window.ildraTinyMceConfig({
        selector:'textarea[name="details_html"]',
        height: noticeIsRide() ? 190 : 300,
        min_height: 190,
        setup: editor => {
            document.querySelector('select[name="event_type_id"]')?.addEventListener('change', () => {
                if (editor.getContainer()) editor.getContainer().style.height = (noticeIsRide() ? 190 : 300) + 'px';
            });
        }
    }));
}
</script>
<?php if($pricingLocked): ?><script>
(() => {
    const type=document.querySelector('select[name="event_type_id"]');
    if(type){const hidden=document.createElement('input');hidden.type='hidden';hidden.name=type.name;hidden.value=type.value;type.after(hidden);type.disabled=true;}
})();
</script><?php endif; ?>

<?php if(ridePricingReady($pdo)): ?><script>
(() => {
    const rideTypes=<?php echo json_encode(rideTypeIds($pdo)); ?>.map(String);
    const table=document.getElementById('pricingRowsTbody');
    const type=document.querySelector('select[name="event_type_id"]');
    const protect=()=>{
        const standard=rideTypes.includes(String(type?.value));
        table?.querySelectorAll('[data-master-hidden]').forEach(el=>el.remove());
        table?.querySelectorAll('input,select').forEach(el=>{
            if(el.type==='hidden' || el.name.startsWith('event_row_enabled['))return;
            if(el.tagName==='SELECT' || el.type==='checkbox'){
                el.disabled=standard;
                if(standard){const hidden=document.createElement('input');hidden.type='hidden';hidden.name=el.name;hidden.value=el.type==='checkbox'?(el.checked?'1':'0'):el.value;hidden.dataset.masterHidden='1';el.after(hidden);}
            }else{el.readOnly=standard;}
        });
        const add=document.getElementById('addPricingRowBtn');if(add)add.hidden=standard;
    };
    if(table)new MutationObserver(records=>{if(records.some(r=>Array.from(r.addedNodes).some(n=>n.nodeName==='TR')))protect();}).observe(table,{childList:true});
    type?.addEventListener('change',protect);protect();
})();
</script><?php endif; ?>
<script src="five_minute_times.js?v=<?php echo (int)filemtime(__DIR__ . '/five_minute_times.js'); ?>"></script>
<script src="event_late_entries.js?v=<?php echo (int)filemtime(__DIR__.'/event_late_entries.js'); ?>" data-reopen-hours="<?php echo (int)$eventSettings['event_late_entry_reopen_hours']; ?>" data-stored="<?php echo !empty($event['late_entry_open_at']) ? '1' : '0'; ?>"></script>
<?php admin_layout_end();
