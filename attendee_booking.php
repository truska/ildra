<?php
declare(strict_types=1);

/** Stable across pricing-row replacement/copy: use ticket code, falling back to its name. */
function attendee_ticket_key(array $ticket): string
{
    return trim((string)($ticket['class_code']??$ticket['code']??'')) ?: trim((string)($ticket['class_name']??$ticket['label']??''));
}
function attendee_ticket_keys(mixed $raw): ?array
{
    if($raw===null)return null;
    if(!is_array($raw))return [];
    return array_values(array_unique(array_filter(array_map(static fn($key)=>is_string($key)?trim($key):'', $raw),static fn($key)=>$key!=='')));
}
function attendee_component_applies(array $component,array $ticket): bool
{
    $keys=attendee_ticket_keys($component['ticket_keys']??null);
    return $keys===null||in_array(attendee_ticket_key($ticket),$keys,true);
}
function attendee_components_for_form(array $components,array $form): array
{
    $enabled=[];$hasList=false;$rules=[];$disabled=[];
    foreach($form as $block){
        if(($block['type']??'')==='component'&&!($block['enabled']??true))$disabled[(int)($block['component_id']??0)]=true;
        if(($block['type']??'')==='component'&&($block['enabled']??true)){$id=(int)($block['component_id']??0);$enabled[$id]=true;$rules[$id]=attendee_ticket_keys($block['ticket_keys']??null);}
        if(($block['type']??'')==='attendee_list'&&($block['enabled']??true))$hasList=true;
    }
    $out=[];
    foreach($components as $component){$id=(int)$component['id'];$perPerson=($component['component_scope']??'booking')==='attendee';
        if(isset($disabled[$id]))continue;
        if(!isset($enabled[$id])&&!($hasList&&$perPerson))continue;
        $component['ticket_keys']=$perPerson?($rules[$id]??null):null;$out[]=$component;
    }
    return $out;
}
function attendee_validate_ticket_rules(array $form,array $tickets,array &$alerts): void
{
    $keys=[];foreach($tickets as $ticket)if(!empty($ticket['enabled'])){$key=attendee_ticket_key($ticket);$keys[$key]=($keys[$key]??0)+1;}
    foreach($form as $block){
        if(($block['type']??'')!=='component'||!($block['enabled']??true)||!array_key_exists('ticket_keys',$block)||$block['ticket_keys']===null)continue;
        if(!is_array($block['ticket_keys'])){$alerts[]=['type'=>'danger','message'=>'Choose valid ticket types for the attendee menu.'];return;}
        foreach(attendee_ticket_keys($block['ticket_keys']) as $key)if(($keys[$key]??0)!==1){$alerts[]=['type'=>'danger','message'=>'An attendee menu references a missing or ambiguous ticket. Give each ticket a unique code/name and reselect its menu ticket types.'];return;}
    }
}

function attendee_selection(array $component,mixed $raw,array &$alerts,string $context): array
{
    $raw=is_array($raw)?$raw:[$raw];$ids=[];$invalid=false;
    foreach($raw as $id){if(!is_scalar($id)||!ctype_digit((string)$id)||(int)$id<=0){$invalid=true;continue;}$ids[]=(int)$id;}
    $ids=array_values(array_unique($ids));
    $options=[];foreach((array)($component['options']??[]) as $option)$options[(int)$option['id']]=$option;
    if(($component['input_kind']??'')==='choice_single'&&count($ids)>1)$invalid=true;
    $chosen=[];foreach($ids as $id){if(!isset($options[$id])){$invalid=true;continue;}$chosen[]=$options[$id];}
    $label=(string)($component['label_override']??$component['name']??'an option');
    if($invalid)$alerts[]=['type'=>'danger','message'=>'Choose valid options for '.$label.' for '.$context.'.'];
    if(!empty($component['is_required'])&&!$chosen)$alerts[]=['type'=>'danger','message'=>'Choose '.$label.' for '.$context.'.'];
    $value=array_map(static fn($option)=>['id'=>(int)$option['id'],'label'=>(string)$option['label'],'note'=>(string)($option['note']??''),'price_adjustment'=>round(price_to_number($option['price_adjustment']??0),2)],$chosen);
    return ['value'=>$value,'total'=>array_sum(array_map(static fn($option)=>(int)round($option['price_adjustment']*100),$value))/100];
}

/** Ticket and all prices/menus come from the current server catalogue, never POST labels/prices. */
function attendee_build_booking(array $posted,array $tickets,array $perPerson,array $perBooking,array &$alerts): array
{
    $email=is_string($posted['contact_email']??null)?trim($posted['contact_email']):'';
    $phone=is_string($posted['contact_phone']??null)?trim($posted['contact_phone']):'';
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>255)$alerts[]=['type'=>'danger','message'=>'Provide a valid booking contact email.'];
    if(mb_strlen($phone)>60)$alerts[]=['type'=>'danger','message'=>'Contact phone must be 60 characters or fewer.'];
    $rows=$posted['attendees']??[];
    if(!is_array($rows)||count($rows)>100){$alerts[]=['type'=>'danger','message'=>'Add between 1 and 100 attendees.'];$rows=[];}
    $map=[];foreach($tickets as $ticket)$map[(string)$ticket['value']]=$ticket;
    $total=0;$people=[];$booking=[];
    $bookingChoices=is_array($posted['booking_choices']??null)?$posted['booking_choices']:[];
    foreach($perBooking as $component){$selection=attendee_selection($component,$bookingChoices[(int)$component['id']]??[],$alerts,'this booking');if(!$selection['value'])continue;$total+=(int)round($selection['total']*100);$booking[]=attendee_component_snapshot($component,$selection);}
    foreach($rows as $row){
        if(!is_array($row)){$alerts[]=['type'=>'danger','message'=>'Invalid attendee details.'];continue;}
        $first=is_string($row['first_name']??null)?trim($row['first_name']):'';$last=is_string($row['last_name']??null)?trim($row['last_name']):'';
        $ticketValue=is_scalar($row['ticket']??null)?(string)$row['ticket']:'';
        if($first===''&&$last===''&&$ticketValue===''&&empty($row['choices']))continue;
        if($first===''||$last===''||mb_strlen($first)>120||mb_strlen($last)>120){$alerts[]=['type'=>'danger','message'=>'Each attendee needs a first name and surname (maximum 120 characters each).'];continue;}
        $ticket=$map[$ticketValue]??null;if(!$ticket){$alerts[]=['type'=>'danger','message'=>'Choose a ticket type for '.$first.'.'];continue;}
        $price=round(price_to_number($ticket['price']??0),2);$line=(int)round($price*100);$components=[];
        $choices=is_array($row['choices']??null)?$row['choices']:[];
        foreach($perPerson as $component){
            // Ignore every submitted value for menus that do not apply to this ticket.
            if(!attendee_component_applies($component,$ticket))continue;
            $selection=attendee_selection($component,$choices[(int)$component['id']]??[],$alerts,$first.' '.$last);
            if(!$selection['value'])continue;$line+=(int)round($selection['total']*100);$components[]=attendee_component_snapshot($component,$selection);
        }
        $people[]=['first_name'=>$first,'last_name'=>$last,'name'=>$first.' '.$last,'ticket'=>['pricing_row_id'=>$ticket['pricing_row_id']??null,'key'=>attendee_ticket_key($ticket),'label'=>(string)$ticket['label'],'price'=>$price],'components'=>$components,'total'=>$line/100];$total+=$line;
    }
    if(!$people)$alerts[]=['type'=>'danger','message'=>'Add at least one attendee.'];
    return ['price'=>$total/100,'metadata'=>['contact_email'=>$email,'contact_phone'=>$phone?:null,'attendees'=>$people,'attendee_count'=>count($people),'components'=>$booking]];
}
function attendee_component_snapshot(array $component,array $selection): array
{
    return ['id'=>(int)$component['id'],'label'=>$component['label_override']??$component['name'],'input_kind'=>$component['input_kind'],'value'=>$selection['value'],'line_total'=>round($selection['total'],2)];
}
function attendee_options(array $components,string $prefix,array $saved=[],bool $perPerson=false): void
{
    echo '<div class="row g-3 mt-0">';
    foreach($components as $component){
        $kind=(string)($component['input_kind']??'choice_single');$required=!empty($component['is_required']);
        echo '<fieldset class="col-12 col-lg-4" data-attendee-component data-required="'.($required?'1':'0').'"'.($perPerson?' data-ticket-keys="'.h(json_encode($component['ticket_keys']??null)).'"':'').'><legend class="fs-6 mb-1">'.h((string)($component['label_override']??$component['name'])).($required?' *':'').'</legend>';
        if(!empty($component['description']))echo '<div class="choice-note mb-1">'.h(strip_tags((string)$component['description'])).'</div>';
        echo '<div class="text-danger small mb-1" data-menu-error hidden>Please choose an option.</div>';
        $selected=array_filter((array)($saved[(int)$component['id']]??[]),'is_scalar');$selected=array_map('intval',$selected);
        foreach((array)($component['options']??[]) as $option){
            $name=$prefix.'['.(int)$component['id'].']'.($kind==='choice_single'?'':'[]');
            echo '<label class="d-block"><input type="'.($kind==='choice_single'?'radio':'checkbox').'" name="'.h($name).'" value="'.(int)$option['id'].'" data-adjustment="'.h((string)price_to_number($option['price_adjustment']??0)).'"'.(in_array((int)$option['id'],$selected,true)?' checked':'').($required&&$kind==='choice_single'?' required':'').'> '.h((string)$option['label']);
            if(!empty($option['note']))echo ' <span class="choice-note">'.h((string)$option['note']).'</span>';
            if(price_to_number($option['price_adjustment']??0)!==0.0)echo ' ('.h(format_price(price_to_number($option['price_adjustment']))).')';
            echo '</label>';
        }
        echo '</fieldset>';
    }
    echo '</div>';
}
