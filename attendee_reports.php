<?php
declare(strict_types=1);

/** Reports use saved attendee snapshots, never today's menu catalogue or prices. */
function attendee_report_data(array $entries): array
{
    $rows=[];$labels=[];$totals=[];$tickets=[];$dietary=[];
    foreach($entries as $entry){
        $metadata=(array)($entry['metadata']??[]);
        $saved=array_values(array_filter(is_array($metadata['attendees']??null)?$metadata['attendees']:[],'is_array'));
        foreach(attendee_booking_details($metadata) as $index=>$attendee){
            $choices=[];$seen=[];
            foreach((array)($saved[$index]['components']??[]) as $component){
                if(!is_array($component))continue;
                $label=trim((string)($component['label']??'Choice')) ?: 'Choice';
                foreach((array)($component['value']??[]) as $option){
                    if(!is_array($option))continue;$value=trim((string)($option['label']??''));if($value==='')continue;
                    $key=$label."\0".$value;if(isset($seen[$key]))continue;$seen[$key]=true;
                    $labels[$label]=true;$choices[$label][]=$value;$totals[$label][$value]=($totals[$label][$value]??0)+1;
                }
            }
            $row=$attendee+['booking_ref'=>(string)($entry['booking_ref']??''),'contact_name'=>(string)($entry['contact_name']??''),'contact_email'=>(string)($entry['contact_email']??'')];
            $row['selections']=$choices;$rows[]=$row;
            $ticket=$attendee['ticket']?:'Unspecified ticket';$tickets[$ticket]=($tickets[$ticket]??0)+1;
            if($attendee['dietary_requirements']!=='')$dietary[]=$row;
        }
    }
    foreach($totals as &$options)uksort($options,'strnatcasecmp');unset($options);
    uksort($tickets,'strnatcasecmp');
    usort($rows,static fn($a,$b)=>strnatcasecmp($a['name'],$b['name'])?:strnatcasecmp($a['booking_ref'],$b['booking_ref']));
    return ['rows'=>$rows,'labels'=>array_map('strval',array_keys($labels)),'totals'=>$totals,'tickets'=>$tickets,'dietary'=>$dietary,'attendee_count'=>count($rows)];
}
