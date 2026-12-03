<?php if (empty($isLoggedIn) || empty($currentUser)) return; ?>
<style>
#entryPersonModal .modal-content {
 max-height:calc(100vh - var(--bs-modal-margin) - var(--bs-modal-margin));
 max-height:calc(100dvh - var(--bs-modal-margin) - var(--bs-modal-margin));
}
#entryPersonForm { display:flex;flex-direction:column;flex:1 1 auto;min-height:0;overflow:hidden; }
#entryPersonForm .modal-body { min-height:0;overflow-y:auto;overscroll-behavior:contain;scrollbar-gutter:stable;padding:1rem; }
#entryPersonForm .modal-footer { flex-shrink:0;padding:.65rem 1rem; }
#entryPersonForm .form-label { margin-bottom:.25rem;font-size:.9rem; }
.person-contact-layout{display:grid;gap:0 1.5rem;grid-template-columns:minmax(0,1fr)}
@media(min-width:768px){.person-contact-layout{grid-template-columns:repeat(2,minmax(0,1fr));grid-template-areas:"phone address" "postcode address"}.person-contact-phone{grid-area:phone}.person-contact-postcode{grid-area:postcode}.person-contact-address{grid-area:address;display:flex;flex-direction:column}.person-contact-address textarea{flex:1;min-height:0}}
</style>
<div class="modal fade" id="entryPersonModal" tabindex="-1" aria-labelledby="entryPersonTitle" aria-hidden="true">
 <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><h2 class="modal-title h5" id="entryPersonTitle">Another Person</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <form id="entryPersonForm" action="<?php echo h($basePath); ?>/entry_person.php" method="post" novalidate>
   <div class="modal-body">
    <?php echo csrf_input(); ?><input type="hidden" name="stage" value="email">
    <div class="alert alert-danger d-none" id="entryPersonError" role="alert"></div>
    <p class="small text-muted mb-2">Enter the rider’s email address to check for an existing record. If they have no email, or you don’t know it, leave this blank or enter your own email and add their details.</p>
    <div class="mb-2"><label class="form-label" for="entryPersonEmail">Email address (optional)</label><input class="form-control" type="email" id="entryPersonEmail" name="email" autocomplete="email" maxlength="255"></div>
    <div id="entryPersonDetails" hidden>
     <p class="small text-muted mb-2">Add the rider’s own details to People.</p>
     <div class="row">
      <div class="col-md-6 mb-2"><label class="form-label" for="entryPerson_first_name">First name <span class="text-danger">*</span></label><input class="form-control" id="entryPerson_first_name" name="first_name" type="text" required></div>
      <div class="col-md-6 mb-2"><label class="form-label" for="entryPerson_last_name">Surname <span class="text-danger">*</span></label><input class="form-control" id="entryPerson_last_name" name="last_name" type="text" required></div>
      <div class="col-12"><div class="person-contact-layout">
       <div class="person-contact-phone mb-2"><label class="form-label" for="entryPerson_phone">Phone number <span class="text-danger">*</span></label><input class="form-control" id="entryPerson_phone" name="phone" type="tel" required></div>
       <div class="person-contact-postcode mb-2"><label class="form-label" for="entryPerson_postcode">Postcode <span class="text-danger">*</span></label><input class="form-control" id="entryPerson_postcode" name="postcode" type="text" required></div>
       <div class="person-contact-address mb-2"><label class="form-label" for="entryPerson_address">Address <span class="text-danger">*</span></label><textarea class="form-control" id="entryPerson_address" name="address" rows="4" required></textarea></div>
      </div></div>
      <div class="col-md-6 mb-2"><label class="form-label" for="entryPerson_emergency_contact_name">Emergency contact name <span class="text-danger">*</span></label><input class="form-control" id="entryPerson_emergency_contact_name" name="emergency_contact_name" type="text" required></div>
      <div class="col-md-6 mb-2"><label class="form-label" for="entryPerson_emergency_contact_phone">Emergency contact phone <span class="text-danger">*</span></label><input class="form-control" id="entryPerson_emergency_contact_phone" name="emergency_contact_phone" type="tel" required></div>
      <div class="col-md-6 mb-2"><label class="form-label" for="entryPersonClassification">Junior or Senior <span class="text-danger">*</span></label><select class="form-select" id="entryPersonClassification" name="junior_or_senior" required><option value="">Choose...</option><option>Junior</option><option>Senior</option></select></div>
      <div class="col-md-6 mb-2"><label class="form-label" for="entryPersonDob">Date of birth (required for juniors)</label><input class="form-control" type="date" id="entryPersonDob" name="dob" max="<?php echo date('Y-m-d'); ?>"></div>
     </div>
    </div>
   </div>
   <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success" id="entryPersonSubmit">Continue</button></div>
  </form>
 </div></div>
</div>
