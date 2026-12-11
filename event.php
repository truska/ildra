<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_once __DIR__.'/entry_horses.php';
require_once __DIR__.'/entry_people.php';
require_once __DIR__.'/entry_warnings.php';

$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
$basePath = $basePath === '' ? '' : $basePath;
$siteBase = $basePath ?: '';

$eventId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$event = $eventId > 0 ? fetchEventById($pdo, $eventId) : null;
if ($event && ($event['archive_state'] ?? 'active') !== 'active') $event = null;
$eventImageBatch = $event ? mediaBatchFind($pdo, 'event_images', 'event', $eventId) : null;
$eventImages = $eventImageBatch ? mediaBatchImages($pdo, (int)$eventImageBatch['id']) : [];
$eventImage = $eventImages[0] ?? null;
$publishedRideNotes = $event ? fetchRideNotes($pdo, $eventId) : null;
$showRideNotesLink = ($publishedRideNotes['status'] ?? '') === 'published';
$basket = $_SESSION['basket'] ?? [];

$siteSettings = getSiteSettings($pdo);
$eventContactEmail = trim((string)($siteSettings['company_webmaster_email'] ?? ''));
if (!filter_var($eventContactEmail, FILTER_VALIDATE_EMAIL)) $eventContactEmail = '';
$pages = fetchPages($pdo, true);
if (!$pages) {
    $pages = defaultPages();
}
$navTree = buildNavTree($pages);
$isLoggedIn = !empty($currentUser);
$canManageEventEntries = $event && event_entry_shortcut_is_current($event) && isset(manageable_entry_event_ids($pdo, $currentUser ?? null)[$eventId]);
$canViewAdmin = roleCanAccessAdmin((string)($currentUser['role'] ?? ''));
$canEditPublicEvent = in_array(strtolower((string)($currentUser['role'] ?? '')), ['developer', 'superadmin', 'admin'], true);
$basketCount = count($basket);
if ($event && isThirdPartyEvent($event)) {
    include __DIR__ . '/views/third_party_event.php';
    exit;
}
$people = $isLoggedIn ? fetchMembersForUser($pdo, (int)($currentUser['id'] ?? 0)) : [];
if ($pdo && $people) $people=entryPeopleWithContactGaps($pdo,$people);
$horses=[];$horseCatalogue=['horses'=>[],'own_by_person'=>[],'linked_by_person'=>[],'remembered'=>[]];
$notRegisteredHorse=null;
$notRegisteredHorseId = 1;
if ($isLoggedIn && $pdo) {
    $stmt = $pdo->prepare("SELECT id, owner_user_id, name, is_archived, 0 AS is_linked, 'global' AS link_permission FROM horses WHERE id = :id AND is_archived = 0 LIMIT 1");
    $stmt->execute([':id' => $notRegisteredHorseId]);
    $notRegisteredHorse = $stmt->fetch();
    if ($notRegisteredHorse) {
        $notRegisteredHorse['is_global_placeholder'] = 1;
        $horses[] = $notRegisteredHorse;
    }
}
$peopleWithActiveMembership = [];
$peopleWithCompetitiveMembership = [];
$memberPriceEligibleByPerson = [];
$existingEntryParticipants=['riders'=>[],'horses'=>[]];
$externallyRecognisedPeople = [];
$recognisedHorses = [];
$horsesWithActiveLogbook = [];
if ($isLoggedIn && $pdo && $people) {
    $memberIdSet = [];
    foreach ($people as $p) {
        $memberIdSet[(int)($p['id'] ?? 0)] = true;
    }
    foreach (fetchMemberships($pdo) as $membership) {
        $memberId = (int)($membership['member_id'] ?? 0);
        if ($memberId <= 0 || empty($memberIdSet[$memberId])) {
            continue;
        }
        $status = strtolower((string)($membership['status'] ?? ''));
        if ($status === 'active' && !empty($membership['allows_ride_entries'])) {
            $peopleWithActiveMembership[$memberId] = true;
            if (!empty($membership['allows_competitive_rides'])) {
                $peopleWithCompetitiveMembership[$memberId] = true;
            }
        }
    }
    $existingEntryParticipants=entryExistingParticipants($pdo,$eventId,$basket);
    foreach ($memberIdSet as $personId => $_) {
        $memberPriceEligibleByPerson[$personId] = !empty($peopleWithActiveMembership[$personId]);
    }
}
$recognitionDate = !empty($event['event_date']) ? (string)$event['event_date'] : date('Y-m-d');
if ($isLoggedIn && $pdo) {
    $horseCatalogue=entryHorseCatalogue($pdo,(int)$currentUser['id'],$people,$recognitionDate,$siteSettings);
    $horses=$horseCatalogue['horses'];
    if ($notRegisteredHorse) $horses[]=['id'=>1,'name'=>'Not Registered','is_global_placeholder'=>1];
}
if ($isLoggedIn && $pdo) {
    $externallyRecognisedPeople = externalRecognitionIds($pdo, 'rider', array_column($people, 'id'), $recognitionDate);
    $recognisedHorses = externalRecognitionIds($pdo, 'horse', array_column($horses, 'id'), $recognitionDate);
    $recognitionYear = (int)substr($recognitionDate, 0, 4);
    if ($recognitionYear > 0) {
        $horseIds = array_values(array_unique(array_filter(array_map('intval', array_column($horses, 'id')))));
        if ($horseIds) {
            $in = implode(',', array_fill(0, count($horseIds), '?'));
            $stmt = $pdo->prepare("SELECT horse_id, valid_year, status, purchased_at FROM horse_logbook_purchases WHERE horse_id IN ($in)");
            $stmt->execute($horseIds);
            $settings = getSiteSettings($pdo);
            foreach ($stmt->fetchAll() ?: [] as $logbook) {
                if (annual_product_covers_year($logbook, 'valid_year', $recognitionYear, $settings)) {
                    $horseId = (int)$logbook['horse_id'];
                    $horsesWithActiveLogbook[$horseId] = true;
                    $recognisedHorses[$horseId] = true;
                }
            }
        }
    }
}
$dbEntryCount = (int)($event['entry_count'] ?? 0);
$sessionEntryCount = 0;
foreach ($basket as $item) {
    if ((int)($item['event_id'] ?? 0) === $eventId) {
        $sessionEntryCount++;
    }
}
$totalEntryCount = $dbEntryCount + $sessionEntryCount;
$capacityEnabled = !empty($event['capacity_enabled']);
$capacityLimit = (int)($event['capacity_limit'] ?? 0);
$hasLimit = $capacityEnabled && $capacityLimit > 0;
$isFull = $hasLimit && $totalEntryCount >= $capacityLimit;

$isPublished = function ($row): bool {
    $status = strtolower(trim((string)($row['status'] ?? '')));
    return $status === 'published';
};

if ($event && !$isPublished($event) && !$canViewAdmin) {
    $event = null;
}

$upcomingEvents = array_values(array_filter(fetchEvents($pdo, true), $isPublished));

if (!$event) {
    http_response_code(404);
}

function event_url(array $event, string $basePath): string
{
    $id = (int)($event['id'] ?? 0);
    if ($id <= 0) {
        return '#';
    }
    $slug = slugify((string)($event['title'] ?? 'event'));
    return $basePath . '/events/' . $id . '-' . $slug;
}

$navItemEventsUrl = $basePath . '/events';
$classOptions = [];
$eventTypeId = (int)($event['event_type_id'] ?? 0);
$entryComponents = $event ? fetchEventEntryComponents($pdo, (int)$event['id'], $eventTypeId) : [];
ensureEntryWindowColumns($pdo);
$entryForm = $event ? event_entry_form($event, $entryComponents) : [];
$entryComponentsById = [];
foreach ($entryComponents as $c) {
    $entryComponentsById[(int)($c['id'] ?? 0)] = $c;
}
$componentSelections = $_POST['component'] ?? [];
$componentValues = $_POST['component_value'] ?? [];
$componentSelectFlags = $_POST['component_select'] ?? [];
$componentChoices = $_POST['component_choice'] ?? [];
$hasAnyActiveMembership = !empty($peopleWithActiveMembership);
$entryOpenAt = $event['entry_open_at'] ?? null;
$nonMemberEntryOpenAt = $event['non_member_entry_open_at'] ?? null;
$entryCloseAt = $event['entry_close_at'] ?? null;
$lateEntryCloseAt = $event['late_entry_close_at'] ?? null;
$lateEntryFee = max(0, price_to_number($event['late_entry_fee'] ?? 0));
if (!$entryOpenAt && !empty($event['event_date'])) {
    $entryOpenAt = date('Y-m-d 00:00:00', strtotime($event['event_date'] . ' -1 month'));
}
if (!$nonMemberEntryOpenAt && $entryOpenAt) {
    $nonMemberEntryOpenAt = date('Y-m-d H:i:s', strtotime((string)$entryOpenAt . ' +1 week'));
}
if (!$entryCloseAt && !empty($event['event_date'])) {
    $entryCloseAt = date('Y-m-d 23:59:59', strtotime($event['event_date'] . ' -1 week'));
}
$now = app_local_datetime();
$memberEntryOpenDt = $entryOpenAt ? app_local_datetime((string)$entryOpenAt) : null;
$nonMemberEntryOpenDt = $nonMemberEntryOpenAt ? app_local_datetime((string)$nonMemberEntryOpenAt) : null;
$entryCloseDt = $entryCloseAt ? app_local_datetime((string)$entryCloseAt) : null;
$lateEntryCloseDt = $lateEntryCloseAt ? app_local_datetime((string)$lateEntryCloseAt) : null;
$nonMemberEntriesOpenNow = !$nonMemberEntryOpenDt || $now >= $nonMemberEntryOpenDt;
$entryOpenDt = $hasAnyActiveMembership ? $memberEntryOpenDt : $nonMemberEntryOpenDt;
$entriesOpenNow = true;
$entryStateMessage = '';
if ($entryCloseDt && $now >= $entryCloseDt) {
    $entriesOpenNow = false;
    $entryStateMessage = 'Entries closed on ' . $entryCloseDt->format('jS M Y \a\t H:i');
} elseif ($hasAnyActiveMembership) {
    if ($memberEntryOpenDt && $now < $memberEntryOpenDt) {
        $entriesOpenNow = false;
        $entryStateMessage = 'Member entries open on ' . $memberEntryOpenDt->format('jS M Y \a\t H:i');
        if ($nonMemberEntryOpenDt) {
            $entryStateMessage .= '. Non-member entries open on ' . $nonMemberEntryOpenDt->format('jS M Y \a\t H:i');
        }
    } elseif ($nonMemberEntryOpenDt && $now < $nonMemberEntryOpenDt) {
        $entryStateMessage = 'Member entries are open now. Non-member entries open on ' . $nonMemberEntryOpenDt->format('jS M Y \a\t H:i');
    } else {
        $entryStateMessage = $entryCloseDt ? 'Entries are open until ' . $entryCloseDt->format('jS M Y \a\t H:i') : 'Entries are open';
    }
} elseif ($nonMemberEntryOpenDt && $now < $nonMemberEntryOpenDt) {
    $entriesOpenNow = false;
    if ($memberEntryOpenDt && $now >= $memberEntryOpenDt) {
        $entryStateMessage = 'Member entries are open now. Non-member entries open on ' . $nonMemberEntryOpenDt->format('jS M Y \a\t H:i');
    } else {
        $entryStateMessage = '';
        if ($memberEntryOpenDt) {
            $entryStateMessage = 'Member entries open on ' . $memberEntryOpenDt->format('jS M Y \a\t H:i') . '. ';
        }
        $entryStateMessage .= 'Non-member entries open on ' . $nonMemberEntryOpenDt->format('jS M Y \a\t H:i');
    }
} else {
    $entryStateMessage = $entryCloseDt ? 'Entries are open until ' . $entryCloseDt->format('jS M Y \a\t H:i') : 'Entries are open';
}
$entriesAvailable = ($entriesOpenNow && !$isFull) || $canViewAdmin;
$lateEntriesOpenNow = !$entriesOpenNow && !$isFull && eventLateEntryWindowOpen($event, $now->getTimestamp());
$reopenTimestamp = eventLateEntryOpeningTime($event);
if (!$entriesOpenNow && !$isFull && !empty($event['late_entries_enabled']) && $reopenTimestamp && $now->getTimestamp() < $reopenTimestamp && $entryCloseDt && $now >= $entryCloseDt && $lateEntryCloseDt && $reopenTimestamp < $lateEntryCloseDt->getTimestamp()) {
    $entryStateMessage .= '. Late entries reopen on ' . (new DateTimeImmutable('@'.$reopenTimestamp))->setTimezone(new DateTimeZone('Europe/London'))->format('jS M Y \a\t H:i');
}
if ($lateEntriesOpenNow) $entryStateMessage = 'Late entries are open until ' . $lateEntryCloseDt->format('jS M Y \a\t H:i');
$isLateEntry = $lateEntriesOpenNow && $entryCloseDt && $now >= $entryCloseDt;
$entriesAvailable = ($entriesOpenNow || $lateEntriesOpenNow) && !$isFull || $canViewAdmin;
$eventPricingRows = $event ? fetchEventPricingRows($pdo, (int)($event['id'] ?? 0)) : [];
if ($eventPricingRows) {
    foreach ($eventPricingRows as $row) {
        if (empty($row['enabled'])) {
            continue;
        }
        $label = trim((string)($row['class_name'] ?? ''));
        $code = trim((string)($row['class_code'] ?? ''));
        if ($label === '' && $code === '') {
            continue;
        }
        $rowId = (int)($row['id'] ?? 0);
        $value = $rowId > 0 ? (string)$rowId : ($code !== '' ? $code : $label);
        $classOptions[] = [
            'value' => $value,
            'code' => $code !== '' ? $code : $label,
            'label' => $label !== '' ? $label : $code,
            'class_group' => pricing_class_group($row),
            'price' => format_price((float)($row['price'] ?? 0)),
            'foreign_recognition_price' => $row['foreign_recognition_price'] !== null ? format_price((float)$row['foreign_recognition_price']) : null,
            'is_member_price' => !empty($row['is_member_price']),
            'is_junior_ride' => !empty($row['is_junior_ride']),
            'rider_eligibility' => in_array(($row['rider_eligibility'] ?? ''), ['all', 'junior', 'senior'], true) ? $row['rider_eligibility'] : (!empty($row['is_junior_ride']) ? 'junior' : 'senior'),
            'pricing_row_id' => $rowId > 0 ? $rowId : null,
        ];
    }
}
if (!$eventPricingRows) {
    $classesDecoded = json_decode((string)($event['classes_offered'] ?? ''), true);
    if (is_array($classesDecoded)) {
        foreach ($classesDecoded as $cls) {
            $label = $cls['label'] ?? ($cls['code'] ?? '');
            $code = $cls['code'] ?? $label;
            $price = $cls['price'] ?? '';
            if ($label === '' && $code === '') {
                continue;
            }
            $classOptions[] = [
                'value' => $code,
                'code' => $code,
                'label' => $label ?: $code,
                'class_group' => pricing_class_group($cls),
                'price' => $price === '' ? '' : format_price($price),
                'is_member_price' => null,
                'is_junior_ride' => null,
                'pricing_row_id' => null,
            ];
        }
    }
}

// Non-ride Event Types use the attendee profile. Keep the established ride
// controller below untouched so its validation and recognition rules remain exact.
if ($event && (($event['form_profile'] ?? 'ride') === 'attendees')) {
    require __DIR__ . '/event_attendees.php';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'add_booking') {
    if (!$event) {
        $alerts[] = ['type' => 'danger', 'message' => 'Event not found.'];
    } else {
        // Option A policy: adding entries to a basket requires login.
        if (!$isLoggedIn) {
            $_SESSION['flash_alerts'] = [['type' => 'warning', 'message' => 'Please sign in to enter events.']];
            header('Location: ' . $basePath . '/account');
            exit;
        }
        if ($isFull) {
            $alerts[] = ['type' => 'danger', 'message' => 'This event is now full. No more entries can be added.'];
        }
        if (!$canViewAdmin && !$entriesOpenNow && !$lateEntriesOpenNow) {
            $alerts[] = ['type' => 'danger', 'message' => $entryStateMessage];
        }
        $classCode = trim((string)($_POST['class_code'] ?? ''));
        $riderName = trim((string)($_POST['rider_name'] ?? ''));
        $contactEmail = trim((string)($_POST['contact_email'] ?? ''));
        $contactPhone = trim((string)($_POST['contact_phone'] ?? ''));
        $contactAddress = trim((string)($_POST['contact_address'] ?? ''));
        $contactPostcode = normalise_postcode((string)($_POST['contact_postcode'] ?? ''));
        $emergencyContactName = trim((string)($_POST['emergency_contact_name'] ?? ''));
        $emergencyContactPhone = trim((string)($_POST['emergency_contact_phone'] ?? ''));
        $accompanyingAdult = trim((string)($_POST['accompanying_adult'] ?? ''));
        $horseName = trim((string)($_POST['horse_name'] ?? ''));
        $personId = (int)($_POST['prefill_person'] ?? $_POST['person_id'] ?? 0);
        $horseId = (int)($_POST['prefill_horse'] ?? $_POST['horse_id'] ?? 0);
        $componentSelections = $_POST['component'] ?? [];
        $selectedPersonIsJunior = false;
        $selectedPersonHasActiveMembership = false;
        $selectedPersonHasExternalRecognition = false;
        $selectedHorseIsRecognised = false;
        $selectedPersonCanChooseHorse = false;

        // Resolve the accessible rider and canonical horse; never accept submitted names.
        if ($personId > 0) {
            $p = fetchPersonForUserById($pdo, (int)($currentUser['id'] ?? 0), $personId);
            if (!$p || !empty($p['is_archived'])) {
                $personId = 0;
            } else {
                $riderName = trim((string)($p['first_name'] ?? '') . ' ' . (string)($p['last_name'] ?? ''));
                $selectedPersonIsJunior = strcasecmp((string)($p['junior_or_senior'] ?? ''), 'Junior') === 0;
                $selectedPersonHasActiveMembership = !empty($peopleWithActiveMembership[$personId]);
                $selectedPersonHasExternalRecognition = !empty($externallyRecognisedPeople[$personId]);
                $selectedPersonCanChooseHorse=$selectedPersonHasActiveMembership || $selectedPersonHasExternalRecognition;
            }
        }
        if ($personId>0 && !empty($existingEntryParticipants['riders'][$personId])) {
            $alerts[]=['type'=>'danger','message'=>'This rider is already entered for this event.'];
        }
        if (!$canViewAdmin && $personId > 0 && !$selectedPersonHasActiveMembership && !$nonMemberEntriesOpenNow) {
            $alerts[] = ['type' => 'danger', 'message' => 'Non-member entries open on ' . $nonMemberEntryOpenDt->format('jS M Y \\a\\t H:i') . '. Choose a rider with active membership or return after that date.'];
        }
        if ($personId>0 && !$selectedPersonCanChooseHorse) {
            $horseId=$notRegisteredHorse ? $notRegisteredHorseId : 0;
            $horseName=$horseId ? 'Not Registered' : '';
        } elseif ($selectedPersonCanChooseHorse) {
            $availableHorses=array_column($horseCatalogue['horses'],null,'id');
            $h=$availableHorses[$horseId]??null;
            if ($horseId===$notRegisteredHorseId && $notRegisteredHorse) $horseName='Not Registered';
            elseif (!$h) $horseId=0;
            else { $horseName=(string)$h['name'];$selectedHorseIsRecognised=true; }
        } else $horseId=0;

        $selectedClass = null;
        foreach ($classOptions as $cls) {
            if ((string)($cls['value'] ?? $cls['code']) === $classCode) {
                $selectedClass = $cls;
                break;
            }
        }
        $bookingTypeSlug = strtolower(trim((string)($event['event_type_name'] ?? '')));
        $bookingTypeId = (int)($event['event_type_id'] ?? 0);
        $bookingTypeLabel = $event['event_type_name'] ?? ucfirst($bookingTypeSlug !== '' ? $bookingTypeSlug : 'ride');

        if (!$selectedClass) {
            $alerts[] = ['type' => 'danger', 'message' => 'Please choose a class to book.'];
        }
        if ($personId <= 0 || $horseId <= 0 || $riderName === '' || $horseName === '' || $contactEmail === '') {
            $alerts[] = ['type' => 'danger', 'message' => 'Choose a rider and horse, and provide a contact email.'];
        }
        if ($contactPhone === '' || $contactPostcode === '' || $contactAddress === '') {
            $alerts[] = ['type' => 'danger', 'message' => 'Provide a contact phone number, postcode and address.'];
        }
        if (mb_strlen($contactAddress) > 4000) $alerts[] = ['type'=>'danger','message'=>'Address must be 4,000 characters or fewer.'];
        if ($contactEmail !== '' && !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
            $alerts[] = ['type' => 'danger', 'message' => 'Provide a valid contact email.'];
        }
        if ($emergencyContactName === '' || $emergencyContactPhone === '') {
            $alerts[] = ['type' => 'danger', 'message' => 'Provide an emergency contact name and phone number for this ride.'];
        }
        $selectedClassGroup = $selectedClass ? (string)($selectedClass['class_group'] ?? 'OTHER') : '';
        $isCompetitiveClass = in_array($selectedClassGroup, ['CTR','ER'], true);
        if ($selectedClass && !empty($selectedClass['is_member_price'])) {
            if ($personId <= 0) {
                $alerts[] = ['type' => 'danger', 'message' => 'Choose a member above to use member pricing.'];
            } elseif (!$isCompetitiveClass && empty($memberPriceEligibleByPerson[$personId])) {
                $alerts[] = ['type' => 'danger', 'message' => 'Member pricing is not available for the selected person.'];
            } elseif ($isCompetitiveClass && empty($peopleWithCompetitiveMembership[$personId]) && !$selectedPersonHasExternalRecognition) {
                $alerts[] = ['type' => 'danger', 'message' => 'CTR and ER classes require an ILDRA member or an externally recognised rider.'];
            }
        }
        if ($isCompetitiveClass && !$selectedHorseIsRecognised) {
            $alerts[] = ['type' => 'danger', 'message' => 'CTR and ER classes require a horse with a valid ILDRA logbook or approved external recognition.'];
        }
        if ($selectedClass && (!empty($selectedClass['is_junior_ride']) || $selectedPersonIsJunior) && $accompanyingAdult === '') {
            $alerts[] = ['type' => 'danger', 'message' => 'Accompanying adult is required for junior rides.'];
        }

        if (!$alerts) {
            // Re-evaluate capacity before adding (includes current basket)
            $currentDbCount = (int)($event['entry_count'] ?? 0);
            $currentSessionCount = 0;
            foreach ($basket as $item) {
                if ((int)($item['event_id'] ?? 0) === $eventId) {
                    $currentSessionCount++;
                }
            }
            $currentTotal = $currentDbCount + $currentSessionCount;
            $limitEnabled = !empty($event['capacity_enabled']);
            $limit = (int)($event['capacity_limit'] ?? 0);
            $hasLimit = $limitEnabled && $limit > 0;
            if ($hasLimit && $currentTotal >= $limit) {
                $alerts[] = ['type' => 'danger', 'message' => 'This event is full. Your entry was not added.'];
            }
        }

        if (!$alerts && $selectedPersonCanChooseHorse && $horseId>1) {
            try {
                if (entryRememberHorse($pdo,(int)$currentUser['id'],$personId,$horseId,$recognitionDate,$siteSettings)) adminAuditLog($pdo,'entries.horse_linked',$currentUser,'horse',$horseId);
            }
            catch (Throwable $e) { $alerts[]=['type'=>'danger','message'=>$e instanceof PDOException?'This horse could not be linked. Please try again.':$e->getMessage()]; }
        }
        if (!$alerts) {
            $componentsSelected = [];
            $componentsTotal = 0.0;
            foreach ($entryComponents as $component) {
                $compId = (int)($component['id'] ?? 0);
                if ($compId <= 0) {
                    continue;
                }
                $inputKind = $component['input_kind'] ?? 'checkbox';
                $isChoiceGroup = in_array($inputKind, ['choice_single', 'choice_multiple'], true);
                $choiceIds = $isChoiceGroup ? array_values(array_unique(array_filter(array_map('intval', (array)($componentChoices[$compId] ?? []))))) : [];
                if ($inputKind === 'choice_single' && isset($componentChoices[$compId]) && !is_array($componentChoices[$compId])) $choiceIds = [(int)$componentChoices[$compId]];
                $optionMap = []; foreach ((array)($component['options'] ?? []) as $option) $optionMap[(int)($option['id'] ?? 0)] = $option;
                $selectedOptions = [];
                foreach ($choiceIds as $choiceId) if (isset($optionMap[$choiceId])) $selectedOptions[] = $optionMap[$choiceId];
                if ($isChoiceGroup && !empty($component['is_required']) && !$selectedOptions) {
                    $alerts[] = ['type'=>'danger','message'=>'Please choose an option for ' . h($component['name'] ?? 'this question') . '.']; break;
                }
                $rawValue = $inputKind === 'checkbox' ? (isset($componentSelections[$compId]) ? 'on' : '') : trim((string)($componentValues[$compId] ?? ''));
                if (in_array($inputKind, ['text', 'textarea'], true) && $rawValue === '') {
                    $alerts[] = ['type'=>'danger','message'=>'Please complete ' . ($component['label_override'] ?? $component['name'] ?? 'this question') . '.'];
                    break;
                }
                $quantity = $inputKind === 'quantity' ? max(0, (int)$rawValue) : 0;
                $type = $component['type'] ?? 'product';
                $isProduct = $type === 'product';
                $isRequiredFlag = !empty($component['is_required']);
                $price = price_to_number($component['price_override'] ?? $component['price'] ?? 0);
                $hasCost = $isProduct && $price !== 0.0;
                $isRequiredProduct = $isProduct && $hasCost && $isRequiredFlag;
                $isRequiredConsent = !$hasCost && $isRequiredFlag && $inputKind === 'checkbox';
                $selectedFlag = $isChoiceGroup ? !empty($selectedOptions) : ($isRequiredProduct
                    ? true
                    : ($inputKind === 'quantity'
                        ? $quantity > 0
                        : ($isProduct ? isset($componentSelectFlags[$compId]) : ($inputKind === 'checkbox' ? $rawValue !== '' : $rawValue !== ''))));
                // Required no-cost consent checkboxes post component[], regardless of product/question type.
                if ($isRequiredConsent) $selectedFlag = !empty($componentSelections[$compId]);
                if ($isRequiredConsent && !$selectedFlag) {
                    $alerts[] = ['type' => 'danger', 'message' => 'Please accept ' . h($component['name'] ?? 'the required option') . ' to continue.'];
                    break;
                }
                if (!$selectedFlag) {
                    continue;
                }
                $label = $component['label_override'] ?? ($component['name'] ?? 'Extra');
                $choiceTotal = array_sum(array_map(static fn(array $option): float => price_to_number($option['price_adjustment'] ?? 0), $selectedOptions));
                $lineTotal = $isChoiceGroup ? $choiceTotal : ($isProduct && $price !== 0.0
                    ? ($inputKind === 'quantity' ? ($price * $quantity) : $price)
                    : 0.0);
                if ($lineTotal !== 0.0) {
                    $componentsTotal += $lineTotal;
                }
                $componentsSelected[] = [
                    'id' => $compId,
                    'label' => $label,
                    'name' => $component['name'] ?? $label,
                    'type' => $type,
                    'price' => $price,
                    'input_kind' => $inputKind,
                    'value' => $isChoiceGroup ? array_map(static fn(array $option): array => ['id'=>(int)$option['id'],'label'=>(string)$option['label'],'note'=>(string)($option['note'] ?? ''),'price_adjustment'=>price_to_number($option['price_adjustment'] ?? 0)], $selectedOptions) : ($inputKind === 'checkbox' ? null : ($inputKind === 'quantity' ? (string)$quantity : $rawValue)),
                    'quantity' => $inputKind === 'quantity' ? $quantity : null,
                    'line_total' => $lineTotal !== 0.0 ? round($lineTotal, 2) : null,
                ];
            }
            if (!$alerts) {
            $useForeignRecognitionPrice = !empty($selectedClass['is_member_price'])
                && $selectedPersonHasExternalRecognition
                && !$selectedPersonHasActiveMembership
                && ($selectedClass['foreign_recognition_price'] ?? null) !== null;
            $basePrice = price_to_number($useForeignRecognitionPrice
                ? $selectedClass['foreign_recognition_price']
                : ($selectedClass['price'] ?? 0));
            $metadata = [
                'class_code' => $selectedClass['code'],
                'class_label' => $selectedClass['label'],
                'pricing_row_id' => $selectedClass['pricing_row_id'] ?? null,
                'is_member_price' => $selectedClass['is_member_price'] ?? null,
                'is_foreign_recognition_price' => $useForeignRecognitionPrice,
                'is_junior_ride' => $selectedClass['is_junior_ride'] ?? null,
                'rider_eligibility' => $selectedClass['rider_eligibility'] ?? null,
                'class_group' => $selectedClassGroup,
                'rider_name' => $riderName,
                'contact_email' => $contactEmail,
                'contact_phone' => $contactPhone,
                'contact_postcode' => $contactPostcode,
                'contact_address' => $contactAddress,
                'emergency_contact_name' => $emergencyContactName,
                'emergency_contact_phone' => $emergencyContactPhone,
                'accompanying_adult' => $accompanyingAdult !== '' ? $accompanyingAdult : null,
                'horse_name' => $horseName,
                'person_id' => $personId ?: null,
                'horse_id' => $horseId ?: null,
                'base_price' => $basePrice,
                'components' => $componentsSelected,
                'components_total' => $componentsTotal,
                'late_entry_fee' => $isLateEntry ? $lateEntryFee : 0.0,
                'is_late_entry' => $isLateEntry,
            ];
            $entry = [
                'id' => uniqid('bk', true),
                'event_id' => $event['id'],
                'event_title' => $event['title'],
                'price' => $basePrice + $componentsTotal + ($isLateEntry ? $lateEntryFee : 0.0),
                'booking_type' => $bookingTypeSlug !== '' ? $bookingTypeSlug : 'ride',
                    'booking_type_id' => $bookingTypeId ?: null,
                    'booking_type_label' => $bookingTypeLabel,
                    'metadata' => $metadata,
                ];
                if (entryUpdateRiderContact($pdo,(int)$currentUser['id'],$personId,[
                    'phone'=>$contactPhone,'address'=>$contactAddress,'postcode'=>$contactPostcode,'emergency_contact_name'=>$emergencyContactName,'emergency_contact_phone'=>$emergencyContactPhone,
                ],($_POST['save_rider_contact']??'0')==='1')) {
                    adminAuditLog($pdo,'entries.rider_contact_updated',$currentUser,'person',$personId);
                }
                $basket[] = $entry;
                $_SESSION['basket'] = $basket;
                $_SESSION['basket_last_added'] = purchasingBasketClock(getSiteSettings($pdo));
                saveBasketForSession($pdo, session_id(), $basket, $currentUser['id'] ?? null, $_SESSION['basket_last_added']);
                $_SESSION['flash_success'] = 'Entry added to your basket.';
                header('Location: ' . $basePath . '/basket');
                exit;
            }
            }
        }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $event ? h($event['title']) . ' | ' . h($siteSettings['hero_title']) : 'Event not found'; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
    <style>
        :root {
            --green: #146118;
            --green-alt: #1f7c24;
            --cream: #f7f8f1;
            --text-main: #0c2a12;
            --muted: #476146;
        }

        body {
            background: var(--cream);
            color: var(--text-main);
            font-family: 'Manrope', system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            line-height: 1.7;
        }

        .page-hero {
            background: linear-gradient(120deg, rgba(20, 97, 24, 0.9), rgba(20, 97, 24, 0.75)), url('<?php echo h($siteSettings['background_image_url']); ?>') center/cover no-repeat;
            color: #fff;
            padding: 2.5rem 0;
            position: relative;
            overflow: hidden;
        }

        .page-hero::after {
            content: '';
            position: absolute;
            inset: 0;
            background: radial-gradient(circle at 25% 20%, rgba(255, 255, 255, 0.12), transparent 32%);
            z-index: 0;
        }

        .page-hero .container {
            position: relative;
            z-index: 2;
        }

        .card-soft {
            border-radius: 18px;
            border: 1px solid rgba(0, 0, 0, 0.04);
            box-shadow: 0 18px 48px rgba(0, 0, 0, 0.08);
            background: #fff;
        }

        .rider-notes-cta {
            padding: .65rem 1.1rem;
            font-size: 1.1rem;
            font-weight: 700;
            box-shadow: 0 3px 8px rgba(25, 135, 84, .25);
            transition: transform .2s ease, box-shadow .2s ease;
        }
        .rider-notes-cta:hover,
        .rider-notes-cta:focus-visible {
            transform: translateY(-2px);
            box-shadow: 0 6px 16px rgba(25, 135, 84, .4);
            animation: rider-notes-wobble .35s ease-in-out;
        }
        @keyframes rider-notes-wobble {
            0%, 100% { transform: translateY(-2px) rotate(0); }
            30% { transform: translateY(-2px) rotate(-2deg); }
            70% { transform: translateY(-2px) rotate(2deg); }
        }
        @media (prefers-reduced-motion: reduce) {
            .rider-notes-cta { transition: none; }
            .rider-notes-cta:hover,
            .rider-notes-cta:focus-visible { animation: none; transform: none; }
        }

        .card-strong {
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.12);
        }

        .logo-badge {
            width: 48px;
            height: 48px;
            background: #fffbef;
            border-radius: 50%;
            display: grid;
            place-items: center;
            border: 2px solid #dce705;
            color: var(--green);
            font-weight: 800;
        }

        .meta-chip {
            background: rgba(20, 97, 24, 0.1);
            color: var(--green);
            padding: 6px 10px;
            border-radius: 999px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-weight: 700;
        }

        .section-title {
            font-size: 1.1rem;
            font-weight: 800;
            letter-spacing: 0.01em;
        }

        .entry-state {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 12px;
            border-radius: 999px;
            font-weight: 800;
            letter-spacing: 0.01em;
            font-size: 1rem;
        }

        .entry-state-opening { background: rgba(13,110,253,0.14); color: #0d6efd; }
        .entry-state-open { background: rgba(25,135,84,0.16); color: #198754; }
        .entry-state-closed { background: rgba(220,53,69,0.14); color: #dc3545; }

        .section-block {
            margin-bottom: 1.25rem;
        }

        .form-label {
            font-weight: 600;
        }

        #entryForm .form-control,
        #entryForm .form-select {
            font-family: inherit;
            font-size: 1rem;
            font-weight: 400;
            line-height: 1.5;
        }

        .form-section {
            padding: 0.5rem 0 0.25rem;
            border-bottom: 1px solid rgba(0, 0, 0, 0.035);
        }

        .form-section:last-of-type {
            border-bottom: none;
        }

        .helper-text {
            color: #6b7b6b;
        }

        .validation-message {
            color: #b02a37;
        }

        .entry-fee-total {
            color: var(--text-main);
            font-size: clamp(1.2rem, 2vw, 1.5rem);
            font-weight: 800;
        }

        .cta-row {
            border-radius: 14px;
            background: rgba(20, 97, 24, 0.06);
            padding: 1rem;
        }

        .btn-enter {
            min-width: 180px;
            min-height: 58px;
            padding: 0.85rem 1.5rem;
            font-size: clamp(1.1rem, 1.5vw, 1.25rem);
            font-weight: 700;
            box-shadow: 0 10px 30px rgba(20, 97, 24, 0.28);
        }

        .btn-secondary-quiet {
            border-color: #d1ded1;
            color: var(--muted);
        }

        .btn-secondary-quiet:hover {
            border-color: var(--green);
            color: var(--green);
        }
        .is-invalid {
            border-color: #dc3545 !important;
            box-shadow: 0 0 0 1px rgba(220,53,69,0.4);
        }

        .event-overview-bar { border-bottom:1px solid #ccc; padding-bottom:1rem; margin-bottom:1.5rem; }
        .event-overview-label { font-size:.76rem; color:#6c757d; text-transform:uppercase; font-weight:700; }
        .event-overview-bar strong { display:block; overflow-wrap:anywhere; }
        .event-summary-copy { overflow-wrap:anywhere; }
        .event-summary-copy img { max-width:100%; height:auto; }
        .event-gallery-main { display:flex; width:100%; margin:0 0 1rem; justify-content:center; border:0; padding:0; background:none; cursor:zoom-in; }
        .event-gallery-main.no-lightbox { cursor:default; }
        .event-gallery-main img { display:block; width:100%; max-width:100%; height:auto; max-height:600px; object-fit:contain; border-radius:12px; box-shadow:0 8px 24px rgba(0,0,0,.12); }
        .event-gallery-caption { margin:0 0 1rem; color:var(--muted); font-size:.9rem; text-align:center; }
        .event-lightbox { position:fixed; inset:0; z-index:4000; display:none; place-items:center; padding:2rem; background:rgba(0,0,0,.9); }
        .event-lightbox.open { display:grid; }
        .event-lightbox img { max-width:94vw; max-height:88vh; object-fit:contain; }
        .event-lightbox-figure { margin:0; max-width:94vw; text-align:center; }
        .event-lightbox-caption { margin-top:.65rem; color:#fff; font-size:1rem; }
        .event-lightbox-close { position:absolute; right:1rem; top:.5rem; border:0; background:none; color:#fff; font-size:2.5rem; }
        @media (max-width: 767px) {
            .page-hero {
                padding: 1.75rem 0;
            }
        }
        .event-contact-button{font-size:.8rem;overflow-wrap:anywhere}
        .meta-chip.ride-class-pill{font-size:.8rem;padding:3px 8px;font-weight:600}
    </style>
    <?php include __DIR__ . '/views/header_styles.php'; ?>
</head>

<body>
    <?php include __DIR__ . '/views/header.php'; ?>

    <header class="page-hero">
        <div class="container">
<div class="row align-items-center g-3">
<div class="col-12 col-lg-9">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                <div>
                    <p class="mb-1 text-uppercase small fw-bold text-white-50">Event detail</p>
                    <h1 class="fw-bold mb-1"><?php echo $event ? h($event['title']) : 'Event not found'; ?></h1>
                    <?php if ($event): ?>
                        <?php
                        $eventDate = $event['event_date'] ?? '';
                        $endDate = $event['end_date'] ?? '';
                        $dateRange = h(format_display_date($eventDate, 'Date TBC'));
                        if ($eventDate && $endDate && $endDate !== $eventDate) {
                            $dateRange .= ' to ' . h(format_display_date($endDate, 'Date TBC'));
                        }
                        ?>
                        <div class="text-white-50"><?php echo $dateRange; ?><?php echo !empty($event['venue']) ? ' • ' . h($event['venue']) : ''; ?></div>
                    <?php else: ?>
                        <div class="text-white-50">We could not find that event.</div>
                    <?php endif; ?>
                </div>
                <div class="d-flex flex-column align-items-end gap-2">
                    <a title="ILDRA Events Calendar" class="btn btn-outline-light btn-sm" href="<?php echo h($navItemEventsUrl); ?>">Back to Events</a>
                    <?php if ($showRideNotesLink): ?><a class="btn btn-light btn-sm text-success" href="<?php echo h($siteBase); ?>/ride_notes.php?event_id=<?php echo (int)$eventId; ?>">Rider Notes</a><?php endif; ?>
                </div>
            </div>

</div>
<?php include __DIR__ . '/views/page_heading_actions.php'; ?>
</div>
</div>
    </header>

    <main class="py-5">
        <div class="container">
            <?php include __DIR__ . '/views/alerts.php'; ?>
            <?php if ($event): ?>
                <?php
                $startTime = $event['start_time'] ?? '';
                $endTime = $event['end_time'] ?? '';
                $timeRange = '';
                if (!empty($startTime)) {
                    $timeRange = date('H:i', strtotime($startTime));
                    if (!empty($endTime)) {
                        $timeRange .= ' - ' . date('H:i', strtotime($endTime));
                    }
                } elseif (!empty($endTime)) {
                    $timeRange = 'Until ' . date('H:i', strtotime($endTime));
                }
                $metaParts = [];
                if ($timeRange) {
                    $metaParts[] = $timeRange;
                }
                if (!empty($event['event_type_name'] ?? '')) {
                    $metaParts[] = $event['event_type_name'];
                }
                $classesList = class_names_from_pricing_rows($eventPricingRows);
                if (!$classesList) {
                    $classesList = class_names_from_classes_offered($event['classes_offered'] ?? '');
                }
                $classesList = calendar_ride_type_descriptions($classesList, $siteSettings);
                ?>

                <?php echo render_back_navigation($navItemEventsUrl, 'Back to Events', 'Event navigation'); ?>
                <div class="card-soft p-4 mb-4">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                        <div class="d-flex align-items-center gap-2">
                            <div class="meta-chip"><span class="fw-bold"><?php echo h($event['title']); ?></span></div>
                            <?php if ($canEditPublicEvent): ?><a class="event-editor-tool" href="<?php echo h($basePath); ?>/admin/event_edit.php?id=<?php echo (int)$event['id']; ?>" target="_blank" rel="noopener" title="Edit event" aria-label="Edit event"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i></a><?php endif; ?>
                        </div>
                        <div class="d-flex flex-column align-items-end gap-2">
                            <?php if ($showRideNotesLink): ?><a class="btn btn-success rider-notes-cta" href="<?php echo h($siteBase); ?>/ride_notes.php?event_id=<?php echo (int)$eventId; ?>">Rider Notes</a><?php endif; ?>
                        </div>
                    </div>
                    <?php
                    $isRideEvent = strtolower(trim((string)($event['event_type_name'] ?? $event['event_type'] ?? 'Ride'))) === 'ride';
                    $overviewDate = !empty($event['event_date']) ? (new DateTimeImmutable((string)$event['event_date']))->format('jS M Y') : 'Date TBC';
                    if (!empty($event['end_date']) && $event['end_date'] !== $event['event_date']) {
                        $overviewDate .= ' to ' . (new DateTimeImmutable((string)$event['end_date']))->format('jS M Y');
                    }
                    $overviewVenue = trim((string)($event['venue_name'] ?? '')) ?: (trim((string)($event['venue'] ?? '')) ?: 'Venue TBC');
                    $overviewPostcode = trim((string)($event['venue_postcode'] ?? ''));
                    ?>
                    <div class="event-overview-bar" aria-label="Event summary">
                        <div class="row g-3">
                            <div class="col-12 col-md">
                                <div class="event-overview-label"><?php echo $isRideEvent ? 'Ride Name' : 'Event Name'; ?></div>
                                <strong><?php echo h($event['title']); ?></strong>
                            </div>
                            <div class="col-12 col-md">
                                <div class="event-overview-label">Venue</div>
                                <strong><?php echo h($overviewVenue); ?><?php echo $overviewPostcode !== '' ? ' · ' . h($overviewPostcode) : ''; ?></strong>
                            </div>
                            <div class="col-12 col-md">
                                <div class="event-overview-label">Date</div>
                                <strong><?php echo h($overviewDate); ?></strong>
                            </div>
                            <?php if ($isRideEvent): ?>
                            <div class="col-12 col-md">
                                <div class="event-overview-label">Start Times Between</div>
                                <strong><?php echo $startTime !== '' ? h(date('g:i A', strtotime((string)$startTime))) : 'TBC'; ?> - <?php echo $endTime !== '' ? h(date('g:i A', strtotime((string)$endTime))) : 'TBC'; ?></strong>
                            </div>
                            <?php else: ?>
                            <div class="col-6 col-md">
                                <div class="event-overview-label">Start Time</div>
                                <strong><?php echo $startTime !== '' ? h(substr((string)$startTime,0,5)) : 'TBC'; ?></strong>
                            </div>
                            <div class="col-6 col-md">
                                <div class="event-overview-label"><?php echo $isRideEvent ? 'Last Ride Out' : 'End Time'; ?></div>
                                <strong><?php echo $endTime !== '' ? h(substr((string)$endTime,0,5)) : 'TBC'; ?></strong>
                            </div>
                            <?php endif; ?>
                            <div class="col-12 col-md">
                                <div class="event-overview-label">Entries close</div>
                                <strong><?php echo $entryCloseDt ? h($entryCloseDt->format('jS M Y \a\t H:i')) : 'TBC'; ?></strong>
                            </div>
                        </div>
                    </div>
                    <?php if ($classesList || $eventContactEmail !== '' || $canManageEventEntries): ?>
            <div class="row mb-3">
                <div class="col-12 d-flex flex-wrap align-items-center gap-2" aria-label="Classes offered and email contact">
                    <?php foreach ($classesList as $className): ?><span class="meta-chip ride-class-pill"><?php echo h($className); ?></span><?php endforeach; ?>
                    <?php if ($canManageEventEntries): ?><a class="btn btn-sm btn-danger rounded-pill ms-auto" href="<?php echo h($basePath . '/bookings?event_id=' . $eventId . '#managed-entries'); ?>">Cancel an Entry</a><?php endif; ?>
                    <?php if ($eventContactEmail !== ''): ?><a class="btn btn-sm btn-outline-success rounded-pill event-contact-button <?php echo $canManageEventEntries ? '' : 'ms-auto'; ?>" href="mailto:<?php echo h($eventContactEmail); ?>?subject=<?php echo h(rawurlencode('Inquiry Reference ' . (string)$event['title'])); ?>" aria-label="Contact us about <?php echo h((string)$event['title']); ?>"><i class="fa-solid fa-envelope me-1" aria-hidden="true"></i>Contact Us</a><?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
                    <div class="row g-4 align-items-start event-summary-row">
                        <div class="col-12 col-lg-8 event-summary-copy">
                            <?php if (trim((string)($event['details_html'] ?? '')) !== ''): ?>
                                <div class="event-extra-details mb-4"><?php echo render_wysiwyg((string)$event['details_html']); ?></div>
                            <?php endif; ?>
                            <?php if (!$isRideEvent && trim((string)($event['description'] ?? '')) !== ''): ?>
                                <div class="mb-3"><?php echo render_wysiwyg((string)$event['description']); ?></div>
                            <?php endif; ?>
                            <?php if ($isRideEvent && trim((string)($event['description'] ?? '')) !== ''): ?>
                                <div class="event-description"><?php echo render_wysiwyg((string)$event['description']); ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="col-12 col-lg-4 event-summary-image">
                            <?php if ($eventImage && $eventImageBatch): ?>
                                <?php $eventLightboxEnabled = !array_key_exists('lightbox_enabled', $eventImage) || !empty($eventImage['lightbox_enabled']); ?>
                                <?php if ($eventLightboxEnabled): ?>
                                <button type="button" class="event-gallery-main" data-event-gallery data-lightbox-src="<?php echo h(mediaBatchImageUrl($eventImageBatch, $eventImage, 'original')); ?>" aria-label="Enlarge event image">
                                <?php else: ?>
                                <div class="event-gallery-main no-lightbox">
                                <?php endif; ?>
                                    <img src="<?php echo h(mediaBatchImageUrl($eventImageBatch, $eventImage, 'lg')); ?>" alt="<?php echo h((string)($eventImage['alt_text'] ?: $eventImage['title'] ?: $event['title'])); ?>">
                                <?php if ($eventLightboxEnabled): ?></button><?php else: ?></div><?php endif; ?>
                                <?php if (!empty($eventImage['caption'])): ?><div class="event-gallery-caption"><?php echo h((string)$eventImage['caption']); ?></div><?php endif; ?>
                            <?php else: ?>
                                <?php echo mediaPlaceholderHtml($basePath); ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if (!$entriesAvailable): ?>
                    <div class="card-soft card-strong p-4 mb-4">
                        <h2 class="mb-3">Entry Form</h2>
                        <?php
                            $entryCardClass = 'entry-state-open';
                            $entryCardHeading = 'Entries open';
                            $entryCardDetail = $entryStateMessage;
                            if ($isFull) {
                                $entryCardClass = 'entry-state-closed';
                                $entryCardHeading = 'Event full';
                                $entryCardDetail = 'No further entries can be accepted.';
                            } elseif ($entryOpenDt && $now < $entryOpenDt) {
                                $entryCardClass = 'entry-state-opening';
                                $entryCardHeading = 'Entries Not Open Yet';
                                $entryCardDetail = $entryStateMessage;
                            } elseif ($entryCloseDt && $now >= $entryCloseDt) {
                                $entryCardClass = 'entry-state-closed';
                                $entryCardHeading = 'Entries have closed';
                                $entryCardDetail = $entryStateMessage;
                            }
                        ?>
                        <div class="entry-state <?php echo h($entryCardClass); ?> mb-2"><?php echo h($entryCardHeading); ?></div>
                        <div class="text-muted mb-0"><?php echo nl2br(h(str_replace(". Non-member", ".\nNon-member", $entryCardDetail))); ?></div>
                    </div>
                <?php else: ?>
                    <div class="card-soft card-strong p-4 mb-4">
                        <h2 class="mb-3">Entry Form</h2>
                        <div class="mb-3">
                                <?php if ($isFull): ?>
                                    <div class="alert alert-danger mt-2 py-2 mb-0">Event full. No further entries can be accepted.</div>
                                    <br/>
                                <?php elseif ($canViewAdmin && !$entriesOpenNow && !$lateEntriesOpenNow): ?>
                                    <div class="alert alert-warning mt-2 py-2 mb-0">Admin preview:<br><?php echo nl2br(h(str_replace(". Non-member", ".\nNon-member", $entryStateMessage))); ?><?php if ($entryCloseDt): ?><br>Entries close on <?php echo h($entryCloseDt->format('jS M Y \a\t H:i')); ?><?php endif; ?></div>
                                    <br/>
                                <?php elseif ($canViewAdmin): ?>
                                    <div class="alert alert-info mt-2 py-2 mb-0">Admin note: <?php echo nl2br(h(str_replace(". Non-member", ".\nNon-member", $entryStateMessage))); ?></div>
                                    <br/>
                            <?php endif; ?>

                            <?php if ($isLateEntry): ?>
                                <div class="alert alert-danger mt-2 py-2 mb-3"><strong>Late entry fee: <?php echo h(format_price($lateEntryFee)); ?></strong><br><span class="small">This fee is added because standard entries have closed. Late entries close at <?php echo h($lateEntryCloseDt->format('jS M Y \a\t H:i')); ?>.</span></div>
                            <?php endif; ?>

                            <div class="section-title mb-1">Enter this event</div>
                            <?php if ($isLoggedIn): ?>
                                <div class="text-muted small">Enter your details to take part in this event. Fields marked <span class="text-danger">*</span> are required.</div>
                            <?php else: ?>
                                <div class="text-muted small">Please sign in to enter this event.</div>
                            <?php endif; ?>
                        </div>
                        <?php if ($isFull): ?>
                            <div class="alert alert-danger mb-3">Event full. No further entries can be accepted.</div>
                        <?php endif; ?>
                        <?php if (!$isLoggedIn): ?>
                            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                                <div class="text-muted small mb-0">You’ll need an account so we can attach this entry to you and manage your bookings.</div>
                                <a class="btn btn-success text-center" href="<?php echo h($basePath); ?>/account">Login / Register<br>Membership</a>
                            </div>
                        <?php elseif (!$classOptions): ?>
                            <div class="text-muted small mb-0">No classes available to book.</div>
                        <?php else: ?>
                                <form method="POST" class="row g-2 px-2 px-md-3" id="entryForm" data-address-lookup novalidate>
                                    <?= csrf_input() ?>
                                <input type="hidden" name="action" value="add_booking">
                                <input type="hidden" name="person_id" id="personId" value="">
                                <input type="hidden" name="horse_id" id="horseId" value="">
                                <input type="hidden" name="save_rider_contact" id="saveEmergencyContact" value="0">
                                <input type="hidden" name="rider_name" id="riderName" value="" data-prefill="person.full_name">
                                <input type="hidden" name="horse_name" id="horseName" value="" data-prefill="horse.name">

	                                <?php if ($isLoggedIn): ?>
	                                    <div class="col-12 form-section">
	                                        <div class="fw-bold mb-2">Entries Close<?php if ($isLateEntry ? $lateEntryCloseDt : $entryCloseDt): ?> <?php echo h(($isLateEntry ? $lateEntryCloseDt : $entryCloseDt)->format('jS M Y H:i')); ?><?php endif; ?></div>
	                                        <div class="row g-3">
	                                            <div class="col-12 col-md-6">
	                                                <label class="form-label" for="prefillPerson">Rider <span class="text-danger">*</span></label>
                                                <select class="form-select person-type-select" id="prefillPerson" name="prefill_person" data-required="true">
	                                                    <option value="">Choose...</option>
	                                                    <?php foreach ($people as $p): ?>
	                                                        <?php
	                                                        $pId = (int)($p['id'] ?? 0);
	                                                        $pLabel = trim((string)($p['first_name'] ?? '') . ' ' . (string)($p['last_name'] ?? ''));
	                                                        if ($pLabel === '') {
	                                                            $pLabel = 'Person #' . $pId;
	                                                        }
                                                        $riderAlreadyEntered=!empty($existingEntryParticipants['riders'][$pId]);
                                                        if ($riderAlreadyEntered) $pLabel .= ' (already entered)';
                                                            $isJuniorPerson = strcasecmp((string)($p['junior_or_senior'] ?? ''), 'Junior') === 0;
	                                                        $disableNonMemberRider = !$canViewAdmin && empty($peopleWithActiveMembership[$pId]) && !$nonMemberEntriesOpenNow;
	                                                        ?>
                                                        <option value="<?php echo $pId; ?>" data-member-eligible="<?php echo !empty($memberPriceEligibleByPerson[$pId]) ? '1' : '0'; ?>" data-member-active="<?php echo !empty($peopleWithActiveMembership[$pId]) ? '1' : '0'; ?>" data-member-competitive="<?php echo !empty($peopleWithCompetitiveMembership[$pId]) ? '1' : '0'; ?>" data-external-recognition="<?php echo !empty($externallyRecognisedPeople[$pId]) ? '1' : '0'; ?>" data-person-junior="<?php echo $isJuniorPerson ? '1' : '0'; ?>" <?php echo ($disableNonMemberRider || $riderAlreadyEntered) ? 'disabled' : ''; ?>><?php echo h($pLabel); ?></option>
	                                                    <?php endforeach; ?>
                                                        <option value="another">Another Person</option>
	                                                </select>
	                                                <div class="validation-message small d-none" data-validation-for="prefill_person">Please choose a rider.</div>
                                                <div class="alert alert-warning py-2 px-3 mt-2 mb-0 d-none" id="entryDuplicateNotice" role="status"></div>
	                                                <div class="small text-muted mt-1">
	                                                    <?php if ($people): ?>
	                                                        Select a saved person to pre-fill matching fields.
	                                                    <?php else: ?>
	                                                        No saved people yet.
	                                                    <?php endif; ?>
	                                                </div>
	                                            </div>
	                                            <div class="col-12 col-md-6 d-none" id="entryHorseSelection" hidden>
	                                                <div class="d-flex align-items-center gap-2 mb-2">
                                                    <label class="form-label mb-0" for="prefillHorse">Horse <span class="text-danger" id="horseRequiredMark" hidden>*</span></label>
                                                </div>
                                                <select class="form-select" id="prefillHorse" name="prefill_horse" data-required="false" disabled>
                                                    <option value="">Choose a rider first...</option>
                                                </select>
                                                <div class="validation-message small d-none" data-validation-for="prefill_horse">Please choose a horse.</div>
                                                <div class="small text-muted mt-1" id="entryHorseHint">Choose a rider first.</div>
                                                <div class="text-danger small d-none mt-1" id="entryHorseError" role="alert"></div>
                                                <div class="alert alert-warning py-2 px-3 mt-2 mb-0 d-none" id="entryHorseDuplicateNotice" role="status"></div>
	                                            </div>
	                                        </div>
	                                        <div class="rounded-3 bg-light border p-3 mt-3" id="entrySelectionSummary" aria-live="polite">
	                                            <div><span class="text-muted">Rider:</span> <strong id="selectedRiderSummary">Not selected</strong></div>
	                                            <div id="entryHorseSummaryRow" class="d-none" hidden><span class="text-muted">Horse:</span> <strong id="selectedHorseSummary">Not selected</strong></div>
	                                        </div>
	                                    </div>
	                                <?php endif; ?>

                                <?php foreach ($entryForm as $block): ?>
                                    <?php
                                    $type = $block['type'] ?? '';
                                    $enabled = isset($block['enabled']) ? (bool)$block['enabled'] : true;
                                    if (!$enabled) {
                                        continue;
                                    }
                                    ?>
                                    <?php if ($type === 'classes'): ?>
                                        <div class="col-12 form-section">
                                            <div class="fw-bold mb-2">Class selection</div>
                                            <?php $classGroups = array_values(array_unique(array_map(static fn(array $class): string => (string)$class['class_group'], $classOptions))); ?>
                                            <div class="row g-3">
                                                <div class="col-12 col-md-6">
                                                    <label class="form-label" for="rideTypeSelect">Ride type <span class="text-danger">*</span></label>
                                                    <select class="form-select" id="rideTypeSelect" name="ride_type" data-required="true">
                                                        <option value="">Choose...</option>
                                                        <?php foreach ($classGroups as $classGroup): ?>
                                                            <option value="<?php echo h($classGroup); ?>"><?php echo h($classGroup === 'OTHER' ? 'Other' : $classGroup); ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <div class="validation-message small d-none" data-validation-for="ride_type">Please choose a ride type.</div>
                                                </div>
                                                <div class="col-12 col-md-6">
                                                    <label class="form-label" for="classSelect">Class <span class="text-danger">*</span></label>
                                                    <select name="class_code" class="form-select" id="classSelect" data-required="true">
                                                        <option value="">Choose...</option>
                                                        <?php foreach ($classOptions as $cls): ?>
                                                    <?php
                                                    $memberLabel = '';
                                                    $isMemberPrice = !empty($cls['is_member_price']);
                                                    if (array_key_exists('is_member_price', $cls) && $cls['is_member_price'] !== null) {
                                                        $memberLabel = $isMemberPrice
                                                            ? (in_array((string)$cls['class_group'], ['CTR','ER'], true) ? ', recognised rider' : ', member')
                                                            : ', non-member';
                                                    }
                                                    $lockIcon = $isMemberPrice ? ' 🔒' : '';
                                                    $baseLabel = $cls['label'] . ($cls['price'] !== '' ? ' (' . $cls['price'] . $memberLabel . ')' : '');
                                                    $lockedLabel = $baseLabel . $lockIcon;
                                                    ?>
                                                            <option value="<?php echo h((string)($cls['value'] ?? $cls['code'])); ?>"
                                                            data-price="<?php echo h((string)$cls['price']); ?>"
                                                            data-member-price-value="<?php echo h((string)$cls['price']); ?>"
                                                            data-foreign-price="<?php echo h((string)($cls['foreign_recognition_price'] ?? '')); ?>"
                                                            data-class-label="<?php echo h((string)$cls['label']); ?>"
                                                            data-label="<?php echo h($baseLabel); ?>"
                                                            data-label-locked="<?php echo h($lockedLabel); ?>"
                                                            data-class-group="<?php echo h((string)$cls['class_group']); ?>"
                                                            data-junior-ride="<?php echo !empty($cls['is_junior_ride']) ? '1' : '0'; ?>"
                                                            data-rider-eligibility="<?php echo h((string)($cls['rider_eligibility'] ?? 'senior')); ?>"
                                                            <?php echo $isMemberPrice ? 'data-member-price="1" disabled' : ''; ?>>
                                                        <?php echo h($lockedLabel); ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <div class="small helper-text" id="classPriceHint">Price will show when you pick a class. To unlock member rates, choose a member above.</div>
                                                    <div class="validation-message small d-none" data-validation-for="class_code">Please choose a class.</div>
                                                </div>
                                            </div>
                                        </div>
                                    <?php elseif ($type === 'rider_details'): ?>
                                        <div class="col-12 form-section d-none" id="juniorRideSection">
                                            <div class="mb-0 d-none" id="juniorRideFields">
                                                <label class="form-label" for="accompanyingAdult">Accompanying adult <span class="text-danger">*</span></label>
                                                <input type="text" name="accompanying_adult" id="accompanyingAdult" class="form-control" value="<?php echo h((string)($_POST['accompanying_adult'] ?? '')); ?>">
                                                <div class="validation-message small d-none" data-validation-for="accompanying_adult">Accompanying adult is required for junior rides.</div>
                                                <div class="small text-muted mt-1">This field is only needed for junior ride categories.</div>
                                            </div>
                                        </div>
                                    <?php elseif ($type === 'horse_details'): ?>
                                        <?php /* Horse details come from the required selection above. */ ?>
                                    <?php elseif ($type === 'contact'): ?>
                                        <div class="col-12 form-section">
                                            <div class="fw-bold mb-2">Contact information</div>
                                            <div class="mb-3">
                                                <label class="form-label" for="contactEmail">Email <span class="text-danger">*</span></label>
                                                <input type="email" name="contact_email" id="contactEmail" class="form-control" value="<?php echo h($currentUser['email'] ?? ''); ?>" data-required="true" data-prefill="person.email">
                                                <div class="validation-message small d-none" data-validation-for="contact_email">Please enter a valid email.</div>
                                            </div>
                                            <div class="mb-0">
                                                <label class="form-label" for="contactPhone">Phone <span class="text-danger">*</span></label>
                                                <input type="text" name="contact_phone" id="contactPhone" class="form-control" placeholder="+44..." value="<?php echo h((string)($_POST['contact_phone'] ?? '')); ?>" data-prefill="person.phone" data-required="true" required>
                                                <div class="validation-message small d-none" data-validation-for="contact_phone">Please enter a phone number.</div>
                                            </div>
                                            <div class="row g-3 mt-0">
                                            <div class="col-12 col-md-6">
                                                <label class="form-label" for="contactPostcode">Postcode <span class="text-danger">*</span></label>
                                                <input type="text" name="contact_postcode" id="contactPostcode" class="form-control" value="<?php echo h(normalise_postcode((string)($_POST['contact_postcode'] ?? ''))); ?>" data-prefill="person.postcode" data-required="true" required autocomplete="postal-code" autocapitalize="characters" spellcheck="false" style="text-transform:uppercase">
                                                <div class="validation-message small d-none" data-validation-for="contact_postcode">Please enter a postcode.</div>
                                            </div>
                                            <div class="col-12 col-md-6 d-flex flex-column">
                                                <label class="form-label" for="contactAddress">Address <span class="text-danger">*</span></label>
                                                <textarea name="contact_address" id="contactAddress" class="form-control flex-grow-1" rows="3" data-prefill="person.address" data-required="true" required autocomplete="street-address"><?php echo h((string)($_POST['contact_address'] ?? '')); ?></textarea>
                                                <div class="validation-message small d-none" data-validation-for="contact_address">Please select or enter an address.</div>
                                            </div>
                                            </div>
                                            <div class="row g-3 mt-1">
                                                <div class="col-12 col-md-6">
                                                    <label class="form-label" for="emergencyContactName">Emergency contact name <span class="text-danger">*</span></label>
                                                    <input type="text" name="emergency_contact_name" id="emergencyContactName" class="form-control" value="<?php echo h((string)($_POST['emergency_contact_name'] ?? '')); ?>" data-required="true" data-prefill="person.emergency_contact_name">
                                                    <div class="validation-message small d-none" data-validation-for="emergency_contact_name">Please enter an emergency contact name.</div>
                                                </div>
                                                <div class="col-12 col-md-6">
                                                    <label class="form-label" for="emergencyContactPhone">Emergency contact phone <span class="text-danger">*</span></label>
                                                    <input type="text" name="emergency_contact_phone" id="emergencyContactPhone" class="form-control" value="<?php echo h((string)($_POST['emergency_contact_phone'] ?? '')); ?>" data-required="true" data-prefill="person.emergency_contact_phone">
                                                    <div class="validation-message small d-none" data-validation-for="emergency_contact_phone">Please enter an emergency contact phone number.</div>
                                                </div>
                                            </div>
                                        </div>
                                    <?php elseif ($type === 'component'): ?>
                                        <?php
                                        $cid = (int)($block['component_id'] ?? 0);
                                        if ($cid <= 0 || !isset($entryComponentsById[$cid])) {
                                            continue;
                                        }
                                        $component = $entryComponentsById[$cid];
                                        $compId = $cid;
                                        $label = $component['label_override'] ?? ($component['name'] ?? 'Extra');
                                        $ctype = $component['type'] ?? 'product';
                                        $inputKind = $component['input_kind'] ?? 'checkbox';
                                        $price = price_to_number($component['price_override'] ?? $component['price'] ?? 0);
                                        $isChecked = isset($componentSelections[$compId]);
                                        $inputValue = $componentValues[$compId] ?? '';
                                        $quantityValue = max(0, (int)$inputValue);
                                        $hasCost = $ctype === 'product' && $price !== 0.0;
                                        $isRequiredFlag = !empty($component['is_required']);
                                        $isRequiredProduct = $ctype === 'product' && $hasCost && $isRequiredFlag;
                                        $isRequiredConsent = !$hasCost && $isRequiredFlag && $inputKind === 'checkbox';
                                        $description = trim((string)($component['description'] ?? ''));
                                        $descriptionHtml = $description !== '' ? render_wysiwyg($description) : '';
                                        $showSelector = $ctype === 'product' && !$isRequiredProduct;
                                        ?>
                                        <div class="col-12 form-section">
                                            <div class="component-card border rounded p-3" data-price="<?php echo h($price); ?>" data-product="<?php echo $ctype === 'product' ? '1' : '0'; ?>" data-required="<?php echo $isRequiredProduct ? '1' : '0'; ?>">
                                                <div class="fw-bold mb-2"><?php echo h($label); ?><?php if (in_array($inputKind,['text','textarea'],true)): ?> <span class="text-danger">*</span><?php endif; ?></div>
                                                <?php if ($descriptionHtml !== ''): ?>
                                                    <div class="text-muted small mb-3"><?php echo $descriptionHtml; ?></div>
                                                <?php endif; ?>
                                                <?php if (in_array($inputKind, ['choice_single', 'choice_multiple'], true)): ?>
                                                    <?php $selectedChoiceIds = array_map('intval', (array)($componentChoices[$compId] ?? [])); if ($inputKind === 'choice_single' && !is_array($componentChoices[$compId] ?? null)) $selectedChoiceIds = [(int)($componentChoices[$compId] ?? 0)]; ?>
                                                    <div class="vstack gap-2">
                                                        <?php foreach ((array)($component['options'] ?? []) as $option): ?>
                                                            <?php $optionId = (int)($option['id'] ?? 0); $adjustment = price_to_number($option['price_adjustment'] ?? 0); $choiceId = 'component_choice_' . $compId . '_' . $optionId; ?>
                                                            <div class="form-check border rounded p-2 mb-0">
                                                                <input class="form-check-input ms-0 me-2 component-choice" data-price-adjustment="<?php echo h((string)$adjustment); ?>" type="<?php echo $inputKind === 'choice_single' ? 'radio' : 'checkbox'; ?>" id="<?php echo h($choiceId); ?>" name="component_choice[<?php echo $compId; ?>]<?php echo $inputKind === 'choice_multiple' ? '[]' : ''; ?>" value="<?php echo $optionId; ?>" <?php echo in_array($optionId, $selectedChoiceIds, true) ? 'checked' : ''; ?> <?php echo $isRequiredFlag && $inputKind === 'choice_single' ? 'required' : ''; ?>><label class="form-check-label" for="<?php echo h($choiceId); ?>"><span class="fw-semibold"><?php echo h((string)($option['label'] ?? '')); ?></span><?php if ($adjustment != 0.0): ?> <span class="text-muted small"><?php echo $adjustment > 0 ? '+' : '−'; ?><?php echo h(format_price(abs($adjustment))); ?></span><?php endif; ?><?php if (!empty($option['note'])): ?><span class="d-block text-muted small mt-1"><?php echo h((string)$option['note']); ?></span><?php endif; ?></label>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php elseif ($inputKind === 'none'): ?>
                                                    <?php if ($hasCost && !$showSelector): ?><div class="small text-muted mt-1">+<?php echo h(format_price($price)); ?></div><?php endif; ?>
                                                <?php elseif ($inputKind === 'quantity'): ?>
                                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                                        <input
                                                            type="number"
                                                            min="0"
                                                            step="1"
                                                            class="form-control component-input component-quantity"
                                                            id="component_<?php echo $compId; ?>"
                                                            name="component_value[<?php echo $compId; ?>]"
                                                            value="<?php echo h((string)$quantityValue); ?>"
                                                            style="max-width: 120px;"
                                                        >
                                                        <?php if ($hasCost): ?>
                                                            <span class="badge bg-light text-dark border">£<?php echo h(number_format((float)$price, 2)); ?> each</span>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php elseif ($inputKind === 'checkbox'): ?>
                                                    <?php if ($isRequiredProduct): ?>
                                                        <!-- Mandatory price: no control, just a fixed line item -->
                                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                                            <div class="fw-semibold mb-0">Included automatically</div>
                                                            <span class="badge bg-light text-dark border">Included £<?php echo h(number_format((float)$price, 2)); ?></span>
                                                        </div>
                                                        <div class="text-muted small mb-1">Required add-on, automatically included in your total.</div>
                                                        <input type="hidden" name="component[<?php echo $compId; ?>]" value="1">
                                                    <?php elseif ($isRequiredConsent): ?>
                                                        <div class="form-check d-flex align-items-center gap-2 mb-1">
                                                            <input class="form-check-input component-toggle component-consent-required" type="checkbox" value="1" id="component_select_<?php echo $compId; ?>" name="component[<?php echo $compId; ?>]" <?php echo isset($componentSelections[$compId]) ? 'checked' : ''; ?> required>
                                                            <label class="form-check-label fw-semibold" for="component_select_<?php echo $compId; ?>">I accept all of the above</label>
                                                        </div>
                                                        <div class="text-muted small">Must be accepted to continue.</div>
                                                    <?php else: ?>
                                                        <!-- Optional price: explicit opt-in control -->
                                                        <div class="form-check d-flex align-items-center gap-2 mb-1">
                                                            <input class="form-check-input component-toggle" type="checkbox" value="1" id="component_select_<?php echo $compId; ?>" name="component_select[<?php echo $compId; ?>]" <?php echo isset($componentSelectFlags[$compId]) ? 'checked' : ''; ?> data-price="<?php echo h($price); ?>">
                                                            <label class="form-check-label fw-semibold" for="component_select_<?php echo $compId; ?>"><?php echo $hasCost ? 'Add this option' : 'Select this option'; ?></label>
                                                            <?php if ($hasCost): ?>
                                                                <span class="badge bg-light text-dark border">+£<?php echo h(number_format((float)$price, 2)); ?></span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="text-muted small">Optional add-on. Tick to include.</div>
                                                    <?php endif; ?>
                                                <?php elseif ($inputKind === 'textarea'): ?>
                                                    <textarea class="form-control component-input wysiwyg-field" id="component_<?php echo $compId; ?>" name="component_value[<?php echo $compId; ?>]" rows="3" placeholder="Enter response" data-required="true" required><?php echo h($inputValue); ?></textarea>
                                                    <?php if ($hasCost && !$showSelector): ?><div class="small text-muted mt-1">+<?php echo h(format_price($price)); ?></div><?php endif; ?>
                                                <?php else: ?>
                                                    <input type="text" class="form-control component-input" id="component_<?php echo $compId; ?>" name="component_value[<?php echo $compId; ?>]" value="<?php echo h($inputValue); ?>" placeholder="Enter response" data-required="true" required>
                                                    <?php if ($hasCost && !$showSelector): ?><div class="small text-muted mt-1">+<?php echo h(format_price($price)); ?></div><?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                <?php endforeach; ?>

                                <div class="col-12 mt-2">
                                    <div class="row g-2 align-items-center cta-row">
                                        <div class="col-12 text-danger fw-semibold d-none" id="formErrorSummary" role="alert"></div>
                                        <div class="col-12 col-md-7 d-flex align-items-center gap-3">
                                            <button type="button" class="btn btn-outline-secondary btn-sm py-2 flex-shrink-0 d-inline-flex align-items-center gap-2" data-bs-toggle="modal" data-bs-target="#cancellationPolicyModal"><span>Cancellation<br>Policy</span><i class="fa-solid fa-circle-info" aria-hidden="true"></i></button>
                                            <div class="entry-fee-total" id="classPriceSummary">Total Entry Fee £0.00</div>
                                        </div>
                                        <?php if ($isLateEntry): ?><div class="col-12 text-danger fw-semibold">Late entry fee: <?php echo h(format_price($lateEntryFee)); ?></div><?php endif; ?>
                                        <div class="col-12 col-md-5 text-md-end">
                                            <button class="btn btn-success btn-enter w-100 w-md-auto" id="submitEntry" type="submit" <?php echo $isFull ? 'disabled' : ''; ?>>
                                                <?php echo $isFull ? 'Event full' : 'Enter Event'; ?>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </form>
                            <div class="modal fade" id="saveEmergencyContactModal" tabindex="-1" aria-labelledby="saveEmergencyContactModalLabel" aria-hidden="true">
                                <div class="modal-dialog modal-dialog-centered">
                                    <div class="modal-content">
                                        <div class="modal-header"><h5 class="modal-title" id="saveEmergencyContactModalLabel">Update rider information?</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                                        <div class="modal-body">Can we update your rider information to include this latest information? The following details will be saved: <span id="riderContactUpdateFields"></span>. Other existing details will stay unchanged.</div>
                                        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" id="saveEmergencyContactNo">No, just use for this entry</button><button type="button" class="btn btn-success" id="saveEmergencyContactYes">Yes, save to profile</button></div>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

            <?php else: ?>
                <div class="card-soft p-4">
                    <p class="mb-0">Try another event from the list.</p>
                </div>
            <?php endif; ?>
        </div>
    </main>

    <?php include __DIR__ . '/views/footer.php'; ?>
    <div class="event-lightbox" id="event-lightbox" role="dialog" aria-modal="true" aria-label="Image preview"><button type="button" class="event-lightbox-close" aria-label="Close">&times;</button><figure class="event-lightbox-figure"><img src="" alt=""><figcaption class="event-lightbox-caption"></figcaption></figure></div>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
    <script>(function(){const main=document.querySelector('[data-event-gallery]'),box=document.getElementById('event-lightbox');if(!main||!box)return;const image=box.querySelector('img'),caption=box.querySelector('.event-lightbox-caption'),close=()=>{box.classList.remove('open');image.src='';caption.textContent='';document.body.style.overflow='';};main.addEventListener('click',()=>{image.src=main.dataset.lightboxSrc;image.alt=main.querySelector('img').alt;caption.textContent=document.querySelector('.event-gallery-caption')?.textContent||'';box.classList.add('open');document.body.style.overflow='hidden';});box.querySelector('.event-lightbox-close').addEventListener('click',close);box.addEventListener('click',e=>{if(e.target===box)close();});document.addEventListener('keydown',e=>{if(e.key==='Escape')close();});})();</script>
    <?php render_tinymce_bootstrap(); ?>
    <?php include __DIR__.'/views/entry_person_modal.php'; ?>
    <script type="application/json" id="entryRiderData"><?php echo json_encode(['people'=>array_values($people),'eligibility'=>$memberPriceEligibleByPerson,'active'=>$peopleWithActiveMembership,'competitive'=>$peopleWithCompetitiveMembership,'entered_riders'=>array_intersect_key($existingEntryParticipants['riders'],array_flip(array_column($people,'id'))),'entered_horses'=>array_intersect_key($existingEntryParticipants['horses'],array_flip(array_column($horseCatalogue['horses'],'id'))),'horse_catalogue'=>$horseCatalogue,'event_id'=>$eventId,'horse_endpoint'=>$basePath.'/entry_horse.php'],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); ?></script>
    <script>
        const classSelect = document.getElementById('classSelect');
        const rideTypeSelect = document.getElementById('rideTypeSelect');
        const priceHint = document.getElementById('classPriceHint');
        const entryDuplicateNotice = document.getElementById('entryDuplicateNotice');
        const entryHorseDuplicateNotice = document.getElementById('entryHorseDuplicateNotice');
        const priceSummary = document.getElementById('classPriceSummary');
        const form = document.getElementById('entryForm');
        const submitEntry = document.getElementById('submitEntry');
        const juniorRideFields = document.getElementById('juniorRideFields');
        const juniorRideSection = document.getElementById('juniorRideSection');
        const accompanyingAdult = document.getElementById('accompanyingAdult');
        const saveEmergencyContactInput = document.getElementById('saveEmergencyContact');
        const riderPhoneInput = document.getElementById('contactPhone');
        const emergencyNameInput = document.getElementById('emergencyContactName');
        const emergencyPhoneInput = document.getElementById('emergencyContactPhone');
        const saveEmergencyContactModalEl = document.getElementById('saveEmergencyContactModal');
        const saveEmergencyContactYes = document.getElementById('saveEmergencyContactYes');
        const saveEmergencyContactNo = document.getElementById('saveEmergencyContactNo');
        let emergencyContactPromptResolved = false;
        const resetRiderContactConsent = () => {
            emergencyContactPromptResolved = false;
            if (saveEmergencyContactInput) saveEmergencyContactInput.value = '0';
        };
        [riderPhoneInput,emergencyNameInput,emergencyPhoneInput,document.getElementById('contactPostcode'),document.getElementById('contactAddress')].forEach(input => input?.addEventListener('input',resetRiderContactConsent));

        // Initial prefills are embedded; Another Person refreshes rider data after saving.
        const initialRiderData = JSON.parse(document.getElementById('entryRiderData').textContent);
        const peopleData = initialRiderData.people;
        const memberEligibilityByPerson = initialRiderData.eligibility;
        const memberActiveByPerson = initialRiderData.active;
        const memberCompetitiveByPerson = initialRiderData.competitive;
        const enteredRiders = initialRiderData.entered_riders;
        const enteredHorses = initialRiderData.entered_horses;
        const prefillPerson = document.getElementById('prefillPerson');
        const prefillHorse = document.getElementById('prefillHorse');
        const personIdInput = document.getElementById('personId');
        const horseIdInput = document.getElementById('horseId');
        const selectedRiderSummary = document.getElementById('selectedRiderSummary');
        const selectedHorseSummary = document.getElementById('selectedHorseSummary');

        const setIfEmpty = (el, value) => {
            if (!el || value == null) return;
            const current = (el.value ?? '').trim();
            if (current !== '') return;
            el.value = String(value);
        };

        const applyPrefill = (kind, data) => {
            if (!form) return;
            const targets = form.querySelectorAll('[data-prefill]');
            targets.forEach((el) => {
                const key = el.getAttribute('data-prefill') || '';
                if (!key.startsWith(kind + '.')) return;
                const field = key.slice(kind.length + 1);
                if (kind === 'person' && field === 'full_name') {
                    const fullName = [data.first_name || '', data.last_name || ''].join(' ').trim();
                    el.value = fullName;
                    return;
                }
                if (kind === 'horse' && field === 'name') {
                    el.value = String(data.name || '');
                    return;
                }
                if (Object.prototype.hasOwnProperty.call(data, field)) {
                    setIfEmpty(el, data[field]);
                }
            });
        };

        if (prefillPerson) {
            let previousRider = prefillPerson.value;
            prefillPerson.addEventListener('change', () => {
                if (prefillPerson.value === 'another') {
                    prefillPerson.value = previousRider;
                    document.dispatchEvent(new CustomEvent('entry-add-person'));
                    return;
                }
                resetRiderContactConsent();
                previousRider = prefillPerson.value;
                const id = parseInt(prefillPerson.value || '0', 10) || 0;
                if (personIdInput) personIdInput.value = id ? String(id) : '';
                const person = peopleData.find((p) => parseInt(p.id, 10) === id);
                if (person) {
                    applyPrefill('person', person);
                } else {
                    const riderName = document.getElementById('riderName');
                    if (riderName) riderName.value = '';
                }
                // Addresses belong to the selected rider; do not carry another rider's address across.
                const addressField = document.getElementById('contactAddress');
                const postcodeField = document.getElementById('contactPostcode');
                const savedAddress = String(person?.address || '');
                const savedPostcode = String(person?.postcode || '');
                if (addressField) addressField.value = savedAddress;
                if (postcodeField) postcodeField.value = savedPostcode;
                form.dispatchEvent(new Event('address-person-changed'));
                if (selectedRiderSummary) {
                    selectedRiderSummary.textContent = person
                        ? [person.first_name || '', person.last_name || ''].join(' ').trim()
                        : 'Not selected';
                }
                if (rideTypeSelect) rideTypeSelect.value = '';
                if (classSelect) classSelect.value = '';
                updateMemberPriceAvailability();
                updateClassGroupOptions();
                syncJuniorRideFields();
                setPriceCopy();
                updateTotal();
            });
        }
        document.addEventListener('entry-riders-refreshed', event => {
            const {data, select, personId} = event.detail;
            document.getElementById('entryRiderData').textContent=JSON.stringify(data);
            const rideValue = rideTypeSelect?.value;
            const classValue = classSelect?.value;
            peopleData.splice(0, peopleData.length, ...data.people);
            for (const [target, source] of [[memberEligibilityByPerson,data.eligibility],[memberActiveByPerson,data.active],[memberCompetitiveByPerson,data.competitive],[enteredRiders,data.entered_riders],[enteredHorses,data.entered_horses]]) {
                Object.keys(target).forEach(key => delete target[key]);
                Object.assign(target, source);
            }
            prefillPerson.replaceChildren(...Array.from(select.options, option => option.cloneNode(true)));
            const refreshedRider=prefillPerson.querySelector(`option[value="${Number(personId)}"]`);
            prefillPerson.value = refreshedRider?.disabled ? '' : String(personId);
            prefillPerson.dispatchEvent(new Event('change', {bubbles:true}));
            if (enteredRiders?.[personId] && entryDuplicateNotice) {
                entryDuplicateNotice.textContent='This rider is already entered for this event.';
                entryDuplicateNotice.classList.remove('d-none');
            }
            if (rideValue && Array.from(rideTypeSelect?.options || []).some(option => option.value === rideValue && !option.disabled)) {
                rideTypeSelect.value = rideValue;rideTypeSelect.dispatchEvent(new Event('change',{bubbles:true}));
            }
            if (classValue && Array.from(classSelect?.options || []).some(option => option.value === classValue && !option.disabled)) {
                classSelect.value = classValue;classSelect.dispatchEvent(new Event('change',{bubbles:true}));
            }
        });
        if (prefillHorse) {
            prefillHorse.addEventListener('change', () => {
                const id = parseInt(prefillHorse.value || '0', 10) || 0;
                if (horseIdInput) horseIdInput.value = id ? String(id) : '';
                const selectedName=prefillHorse.selectedOptions[0]?.dataset.horseName || '';
                const horse=selectedName ? {name:selectedName} : null;
                if (horse) {
                    applyPrefill('horse', horse);
                } else {
                    const horseName = document.getElementById('horseName');
                    if (horseName) horseName.value = '';
                }
                if (selectedHorseSummary) {
                    selectedHorseSummary.textContent = horse?.name || 'Not selected';
                }
                updateClassGroupOptions();
            });
        }

        const selectedPersonId = () => parseInt(prefillPerson?.value || '0', 10) || 0;
        const selectedPersonEligible = () => {
            const id = selectedPersonId();
            return !!(id && memberEligibilityByPerson && memberEligibilityByPerson[id]);
        };
        const selectedPersonActiveMember = () => prefillPerson?.selectedOptions?.[0]?.dataset?.memberActive === '1';
        const selectedPersonCompetitiveMember = () => prefillPerson?.selectedOptions?.[0]?.dataset?.memberCompetitive === '1';
        const selectedPersonExternalRecognition = () => prefillPerson?.selectedOptions?.[0]?.dataset?.externalRecognition === '1';
        const selectedHorseRecognised = () => prefillHorse?.selectedOptions?.[0]?.dataset?.recognised === '1';

        const updateEntryDuplicateNotice = () => {
            if (!entryDuplicateNotice) return;
            const riderDuplicate=!!enteredRiders?.[selectedPersonId()];
            entryDuplicateNotice.textContent='This rider is already entered for this event.';
            entryDuplicateNotice.classList.toggle('d-none',!riderDuplicate);
            const horseId=Number(prefillHorse?.value || 0);
            if (entryHorseDuplicateNotice) {
                entryHorseDuplicateNotice.textContent='This horse is already entered in this event.';
                entryHorseDuplicateNotice.classList.toggle('d-none',!(horseId>1 && enteredHorses?.[horseId]));
            }
        };

        const updateMemberPriceAvailability = () => {
            if (!classSelect) return;
            const eligible = selectedPersonEligible();
            updateEntryDuplicateNotice();
            const memberOptions = Array.from(classSelect.options || []).filter((opt) => opt.dataset.memberPrice === '1');
            memberOptions.forEach((opt) => {
                const competitiveRecognition = ['CTR', 'ER'].includes(opt.dataset.classGroup || '') && (selectedPersonCompetitiveMember() || selectedPersonExternalRecognition());
                const optionEligible = eligible || competitiveRecognition;
                const useForeignPrice = selectedPersonExternalRecognition() && !selectedPersonActiveMember() && opt.dataset.foreignPrice !== '';
                const effectivePrice = useForeignPrice ? opt.dataset.foreignPrice : opt.dataset.memberPriceValue;
                const rateLabel = useForeignPrice ? ', Non-ILDRA Member' : (['CTR', 'ER'].includes(opt.dataset.classGroup || '') ? ', recognised rider' : ', member');
                const baseLabel = `${opt.dataset.classLabel} (${effectivePrice}${rateLabel})`;
                const lockedLabel = `${baseLabel} 🔒`;
                opt.dataset.price = effectivePrice;
                opt.disabled = !optionEligible;
                opt.textContent = optionEligible ? baseLabel : lockedLabel;
            });
            const selectedOpt = classSelect.selectedOptions[0];
            const selectedCompetitiveRecognition = ['CTR', 'ER'].includes(selectedOpt?.dataset?.classGroup || '') && (selectedPersonCompetitiveMember() || selectedPersonExternalRecognition());
            if (!eligible && !selectedCompetitiveRecognition && selectedOpt?.dataset?.memberPrice === '1') {
                classSelect.value = '';
            }
        };

        const updateClassGroupOptions = () => {
            if (!classSelect || !rideTypeSelect) return;
            const personIsJunior = prefillPerson?.selectedOptions?.[0]?.dataset?.personJunior === '1';
            const personIsMember = selectedPersonActiveMember();
            const competitiveAllowed = (selectedPersonCompetitiveMember() || selectedPersonExternalRecognition()) && selectedHorseRecognised();
            Array.from(rideTypeSelect.options).forEach((option) => {
                if (['CTR', 'ER'].includes(option.value)) option.disabled = !competitiveAllowed;
            });
            if (['CTR', 'ER'].includes(rideTypeSelect.value) && !competitiveAllowed) rideTypeSelect.value = '';
            const selectedGroup = rideTypeSelect.value;
            Array.from(classSelect.options).forEach((option, index) => {
                if (index === 0) return;
                const groupMatches = option.dataset.classGroup === selectedGroup;
                const eligibility = option.dataset.riderEligibility || (option.dataset.juniorRide === '1' ? 'junior' : 'senior');
                const juniorMatches = eligibility === 'all' || (eligibility === 'junior') === personIsJunior;
                const competitiveMatches = !['CTR', 'ER'].includes(selectedGroup) || competitiveAllowed;
                const memberMatches = ['CTR', 'ER'].includes(selectedGroup)
                    || (option.dataset.memberPrice === '1') === personIsMember;
                option.hidden = !(groupMatches && juniorMatches && competitiveMatches && memberMatches);
            });
            const selectedOption = classSelect.selectedOptions[0];
            if (!selectedGroup || (selectedOption && selectedOption.value && selectedOption.dataset.classGroup !== selectedGroup)) {
                classSelect.value = '';
            }
            updateMemberPriceAvailability();
            const availableOptions = Array.from(classSelect.options).filter((option, index) => index > 0 && !option.hidden && !option.disabled);
            if (!classSelect.value && availableOptions.length === 1) classSelect.value = availableOptions[0].value;
            setPriceCopy();
            syncJuniorRideFields();
            updateTotal();
        };

        if (rideTypeSelect) {
            rideTypeSelect.addEventListener('change', () => {
                if (classSelect) classSelect.value = '';
                updateClassGroupOptions();
            });
        }

        const setPriceCopy = () => {
            if (!classSelect) return;
            const opt = classSelect.selectedOptions[0];
            const price = opt?.dataset?.price ?? '';
            const label = opt?.textContent?.trim() ?? '';
            const personId = selectedPersonId();
            let memberNote = 'To unlock member rates, choose a member above.';
            if (personId) {
                if (selectedPersonExternalRecognition() && !selectedPersonActiveMember()) {
                    memberNote = 'Non-ILDRA Member rate applied where one has been set.';
                } else if (!memberActiveByPerson?.[personId]) {
                    memberNote = 'Selected person does not have an active membership.';
                } else {
                    memberNote = 'Member rates unlocked for the selected person.';
                }
            }
            const hintText = price
                ? `Price for this class: ${price} ${memberNote}`
                : `Price will show when you pick a class. ${memberNote}`;
            if (priceHint) {
                priceHint.textContent = hintText;
            }
        };

        const selectedClassIsJuniorRide = () => {
            const opt = classSelect?.selectedOptions?.[0];
            return opt?.dataset?.juniorRide === '1';
        };
        const selectedPersonIsJunior = () => {
            const opt = prefillPerson?.selectedOptions?.[0];
            return opt?.dataset?.personJunior === '1';
        };

        const syncJuniorRideFields = () => {
            const isJuniorRide = selectedClassIsJuniorRide() || selectedPersonIsJunior();
            if (juniorRideFields) {
                juniorRideFields.classList.toggle('d-none', !isJuniorRide);
            }
            if (juniorRideSection) {
                juniorRideSection.classList.toggle('d-none', !isJuniorRide);
            }
            if (accompanyingAdult) {
                accompanyingAdult.dataset.required = isJuniorRide ? 'true' : 'false';
                accompanyingAdult.required = isJuniorRide;
                if (!isJuniorRide) {
                    const messageEl = form?.querySelector('[data-validation-for="accompanying_adult"]');
                    accompanyingAdult.classList.remove('is-invalid');
                    if (messageEl) {
                        messageEl.classList.add('d-none');
                    }
                }
            }
        };

        const validateField = (field) => {
            if (!form) return true;
            const name = field?.name ?? '';
            const value = (field?.value ?? '').trim();
            const messageEl = form.querySelector(`[data-validation-for="${name}"]`);
            let isValid = value !== '';
            if (isValid && field.type === 'email') {
                isValid = /\S+@\S+\.\S+/.test(value);
            }
            if (messageEl) {
                messageEl.classList.toggle('d-none', isValid);
            }
            field.classList.toggle('is-invalid', !isValid);
            return isValid;
        };

        const focusFirstInvalid = () => {
            if (!form) return false;
            const requiredFields = Array.from(form.querySelectorAll('[data-required="true"]'));
            for (const field of requiredFields) {
                const ok = validateField(field);
                if (!ok) {
                    field.focus({preventScroll:true});
                    field.scrollIntoView({behavior: 'smooth', block: 'center'});
                    const label = form.querySelector(`label[for="${field.id}"]`);
                    const summary = document.getElementById('formErrorSummary');
                    if (summary) {
                        const labelText = label?.textContent?.trim() || 'This field';
                        summary.textContent = `${labelText} is required.`;
                        summary.classList.remove('d-none');
                    }
                    return true;
                }
            }
            const consentBoxes = Array.from(form.querySelectorAll('.component-consent-required'));
            for (const box of consentBoxes) {
                if (!box.checked) {
                    box.classList.add('is-invalid');
                    box.scrollIntoView({behavior: 'smooth', block: 'center'});
                    box.focus({preventScroll:true});
                    const summary = document.getElementById('formErrorSummary');
                    if (summary) {
                        summary.textContent = 'Please accept the required option to continue.';
                        summary.classList.remove('d-none');
                    }
                    return true;
                }
            }
            const summary = document.getElementById('formErrorSummary');
            if (summary) {
                summary.classList.add('d-none');
                summary.textContent = '';
            }
            return false;
        };

        const validateForm = () => {
            if (!form) return true;
            const requiredFields = Array.from(form.querySelectorAll('[data-required="true"]'));
            let allValid = requiredFields.every((field) => validateField(field));
            const requiredConsents = Array.from(form.querySelectorAll('.component-consent-required'));
            requiredConsents.forEach((box) => {
                const ok = box.checked;
                box.classList.toggle('is-invalid', !ok);
                if (!ok) {
                    allValid = false;
                }
            });
            const summary = document.getElementById('formErrorSummary');
            if (summary) {
                if (allValid) {
                    summary.classList.add('d-none');
                    summary.textContent = '';
                } else {
                    summary.textContent = 'Please complete the highlighted required fields.';
                    summary.classList.remove('d-none');
                }
            }
            return allValid;
        };

        const parsePrice = (val) => {
            if (typeof val !== 'string') return Number(val) || 0;
            const num = val.replace(/[^0-9.\\-]/g, '');
            return parseFloat(num) || 0;
        };

        const updateTotal = () => {
            let total = <?php echo $isLateEntry ? number_format($lateEntryFee, 2, '.', '') : '0'; ?>;
            const selectedOpt = classSelect?.selectedOptions?.[0];
            if (selectedOpt?.dataset?.price) {
                total += parsePrice(selectedOpt.dataset.price);
            }
            document.querySelectorAll('.component-card').forEach((card) => {
                const isProduct = card.dataset.product === '1';
                if (!isProduct) {
                    return;
                }
                const price = parsePrice(card.dataset.price || '0');
                const isRequired = card.dataset.required === '1';
                const toggle = card.querySelector('.component-toggle');
                const qtyInput = card.querySelector('.component-quantity');
                const quantity = qtyInput ? Math.max(0, parseInt(qtyInput.value || '0', 10) || 0) : 0;
                const include = isRequired || (qtyInput ? quantity > 0 : (toggle && toggle.checked));
                if (include) {
                    total += qtyInput ? (price * quantity) : price;
                    card.querySelectorAll('.component-input').forEach((inp) => {
                        if (!isRequired && !inp.classList.contains('component-quantity')) {
                            inp.disabled = false;
                        }
                    });
                } else {
                    card.querySelectorAll('.component-input').forEach((inp) => {
                        if (!inp.classList.contains('component-quantity')) {
                            inp.disabled = true;
                        }
                    });
                }
            });
            document.querySelectorAll('.component-choice:checked').forEach((choice) => { total += parsePrice(choice.dataset.priceAdjustment || '0'); });
            if (priceSummary) {
                priceSummary.textContent = `Total Entry Fee £${total.toFixed(2)}`;
            }
        };

        if (form) {
            form.addEventListener('input', (e) => {
                const target = e.target;
                if (target?.matches('[data-required="true"]')) {
                    validateField(target);
                    validateForm();
                }
                if (target?.classList?.contains('component-consent-required')) {
                    validateForm();
                }
                if (target?.classList?.contains('component-toggle') || target?.classList?.contains('component-quantity') || target?.classList?.contains('component-choice') || target === classSelect) {
                    updateTotal();
                }
                if (target === classSelect) {
                    syncJuniorRideFields();
                }
            });
            form.addEventListener('change', (e) => {
                const target = e.target;
                if (target?.matches('[data-required="true"]')) {
                    validateField(target);
                    validateForm();
                }
                if (target?.classList?.contains('component-toggle') || target?.classList?.contains('component-quantity') || target?.classList?.contains('component-choice') || target === classSelect) {
                    updateTotal();
                }
                if (target === classSelect) {
                    syncJuniorRideFields();
                }
            });
            form.addEventListener('submit', (e) => {
                if (enteredRiders?.[selectedPersonId()]) {
                    e.preventDefault();updateEntryDuplicateNotice();prefillPerson?.focus();return;
                }
                syncJuniorRideFields();
                if (!validateForm()) {
                    e.preventDefault();
                    focusFirstInvalid();
                    return;
                }
                const person = peopleData.find((p) => parseInt(p.id, 10) === selectedPersonId());
                const updates = [
                    ['phone',riderPhoneInput,'phone number'],
                    ['postcode',document.getElementById('contactPostcode'),'postcode'],
                    ['address',document.getElementById('contactAddress'),'address'],
                    ['emergency_contact_name',emergencyNameInput,'emergency contact name'],
                    ['emergency_contact_phone',emergencyPhoneInput,'emergency contact phone'],
                ];
                const enteredAddress = (document.getElementById('contactAddress')?.value || '').trim();
                const enteredPostcode = (document.getElementById('contactPostcode')?.value || '').trim();
                const addressPairChanged = person && enteredAddress && enteredPostcode && (
                    person.contact_missing?.address === true || person.contact_missing?.postcode === true ||
                    (Number(person.is_linked || 0) === 0 && (enteredAddress !== (person.address || '').trim() ||
                        enteredPostcode.replace(/\s+/g,'').toUpperCase() !== (person.postcode || '').replace(/\s+/g,'').toUpperCase()))
                );
                const missingUpdates = person ? updates.filter(([field,input]) =>
                    ['address','postcode'].includes(field) ? addressPairChanged :
                        person.contact_missing?.[field] === true && (input?.value || '').trim() !== ''
                ) : [];
                if (!emergencyContactPromptResolved && missingUpdates.length && saveEmergencyContactModalEl && window.bootstrap?.Modal) {
                    document.getElementById('riderContactUpdateFields').textContent = missingUpdates.map(update=>update[2]).join(', ');
                    e.preventDefault();
                    new bootstrap.Modal(saveEmergencyContactModalEl).show();
                }
            });
        }

        const continueEntryAfterEmergencyPrompt = (saveToProfile) => {
            if (emergencyContactPromptResolved) return;
            emergencyContactPromptResolved = true;
            if (saveEmergencyContactInput) saveEmergencyContactInput.value = saveToProfile ? '1' : '0';
            const resumeEntry = () => form?.requestSubmit(submitEntry);
            const modal = window.bootstrap?.Modal.getInstance(saveEmergencyContactModalEl);
            if (modal && saveEmergencyContactModalEl.classList.contains('show')) {
                // Finish dismissing the prompt before resuming the original entry action.
                saveEmergencyContactModalEl.addEventListener('hidden.bs.modal', resumeEntry, {once: true});
                modal.hide();
            } else {
                resumeEntry();
            }
        };
        saveEmergencyContactYes?.addEventListener('click', () => continueEntryAfterEmergencyPrompt(true));
        saveEmergencyContactNo?.addEventListener('click', () => continueEntryAfterEmergencyPrompt(false));

        if (submitEntry) {
            submitEntry.addEventListener('click', () => {
                if (!validateForm()) {
                    focusFirstInvalid();
                }
            });
        }

        if (classSelect) {
            classSelect.addEventListener('change', () => {
                setPriceCopy();
                syncJuniorRideFields();
                updateTotal();
            });
            updateMemberPriceAvailability();
            setPriceCopy();
            syncJuniorRideFields();
        }
        updateClassGroupOptions();
        if (prefillHorse?.value) prefillHorse.dispatchEvent(new Event('change'));
        updateTotal();
        if (window.tinymce) {
            tinymce.init(window.ildraTinyMceConfig({
                selector: 'textarea.wysiwyg-field',
            }));
        }
    </script>
<script src="<?php echo h($basePath); ?>/assets/entry_person.js"></script>
<script src="<?php echo h($basePath); ?>/assets/entry_horses.js?v=<?php echo (int)filemtime(__DIR__.'/assets/entry_horses.js'); ?>"></script>
</body>

</html>
