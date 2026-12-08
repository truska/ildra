<?php // Shared fields for logbook registration and editing an existing horse.
$horseDetailsErrors = $horseDetailsErrors ?? [];
$horseFieldAttributes = static function (string $field) use ($horseDetailsErrors): string {
    return 'id="horse-field-' . h($field) . '"' . (isset($horseDetailsErrors[$field]) ? ' aria-invalid="true" aria-describedby="horse-error-' . h($field) . '"' : '');
};
$horseFieldWarning = static function (string $field) use ($horseDetailsErrors): string {
    return isset($horseDetailsErrors[$field]) ? '<div class="invalid-feedback d-block" id="horse-error-' . h($field) . '">' . h($horseDetailsErrors[$field]) . '</div>' : '';
};
?>
	                                        <div class="col-12">
	                                            <label class="form-label fw-bold" for="horse-field-name">Horse name</label>
	                                            <?php if (!empty($horseDetailsReadOnly)): ?>
<div class="form-control-plaintext border-bottom"><?php echo h((string)($horseDetails['name'] ?? '') ?: '—'); ?></div>
<?php else: ?>
<?php echo $horseFieldWarning('name'); ?>
<input class="form-control<?php echo isset($horseDetailsErrors['name']) ? ' is-invalid' : ''; ?>" name="name" <?php echo $horseFieldAttributes('name'); ?> required value="<?php echo h($horseDetails['name'] ?? ''); ?>">
<?php endif; ?>
	                                        </div>
	                                        <div class="col-12 col-md-6">
	                                            <label class="form-label fw-bold" for="horse-field-breed">Breed</label>
	                                            <?php if (!empty($horseDetailsReadOnly)): ?>
<div class="form-control-plaintext border-bottom"><?php echo h((string)($horseDetails['breed'] ?? '') ?: '—'); ?></div>
<?php else: ?>
<?php echo $horseFieldWarning('breed'); ?>
<input class="form-control<?php echo isset($horseDetailsErrors['breed']) ? ' is-invalid' : ''; ?>" name="breed" <?php echo $horseFieldAttributes('breed'); ?> <?php echo $horseDetailsRequired ? 'required' : ''; ?> value="<?php echo h($horseDetails['breed'] ?? ''); ?>">
<?php endif; ?>
	                                        </div>
	                                        <div class="col-12 col-md-6">
	                                            <label class="form-label fw-bold" for="horse-field-colour">Colour</label>
	                                            <?php if (!empty($horseDetailsReadOnly)): ?>
<div class="form-control-plaintext border-bottom"><?php echo h((string)($horseDetails['colour'] ?? '') ?: '—'); ?></div>
<?php else: ?>
<?php echo $horseFieldWarning('colour'); ?>
<input class="form-control<?php echo isset($horseDetailsErrors['colour']) ? ' is-invalid' : ''; ?>" name="colour" <?php echo $horseFieldAttributes('colour'); ?> <?php echo $horseDetailsRequired ? 'required' : ''; ?> value="<?php echo h($horseDetails['colour'] ?? ''); ?>">
<?php endif; ?>
	                                        </div>
	                                        <div class="col-12 col-md-6">
	                                            <label class="form-label fw-bold" for="horse-field-sex">Sex</label>
	                                            <?php if (!empty($horseDetailsReadOnly)): ?>
<div class="form-control-plaintext border-bottom"><?php echo h((string)($horseDetails['sex'] ?? '') ?: '—'); ?></div>
<?php else: ?>
<?php echo $horseFieldWarning('sex'); ?>
<select class="form-select<?php echo isset($horseDetailsErrors['sex']) ? ' is-invalid' : ''; ?>" name="sex" <?php echo $horseFieldAttributes('sex'); ?> <?php echo $horseDetailsRequired ? 'required' : ''; ?>>
	                                                <option value="">Select...</option>
	                                                <?php
	                                                $sexes = ['Mare', 'Gelding', 'Stallion'];
	                                                foreach ($sexes as $sexOpt):
	                                                ?>
	                                                    <option value="<?php echo h($sexOpt); ?>" <?php echo (($horseDetails['sex'] ?? '') === $sexOpt) ? 'selected' : ''; ?>><?php echo h($sexOpt); ?></option>
	                                                <?php endforeach; ?>
	                                            </select>
<?php endif; ?>
	                                        </div>
	                                        <div class="col-12 col-md-6">
	                                            <label class="form-label fw-bold" for="horse-field-height_cm">Height</label>
	                                            <?php if (!empty($horseDetailsReadOnly)): ?>
<div class="form-control-plaintext border-bottom"><?php echo h((string)($horseDetails['height_cm'] ?? '') ?: '—'); ?> cm</div>
<?php else: ?>
<?php echo $horseFieldWarning('height_cm'); ?>
<select class="form-select<?php echo isset($horseDetailsErrors['height_cm']) ? ' is-invalid' : ''; ?>" name="height_cm" <?php echo $horseFieldAttributes('height_cm'); ?> <?php echo $horseDetailsRequired ? 'required' : ''; ?>>
	                                                <option value="">Select...</option>
	                                                <?php foreach ([102=>'10.0',112=>'11.0',122=>'12.0',127=>'12.2',132=>'13.0',137=>'13.2',142=>'14.0',145=>'14.1',147=>'14.2',150=>'14.3',152=>'15.0',155=>'15.1',157=>'15.2',160=>'15.3',163=>'16.0',165=>'16.1',168=>'16.2',170=>'16.3',173=>'17.0',175=>'17.1',178=>'17.2',180=>'17.3',183=>'18.0'] as $heightCm => $heightHands): ?>
	                                                    <option value="<?php echo $heightCm; ?>" <?php echo ((int)($horseDetails['height_cm'] ?? 0) === $heightCm) ? 'selected' : ''; ?>><?php echo $heightCm; ?> cm [<?php echo h($heightHands); ?> hh]</option>
	                                                <?php endforeach; ?>
	                                            </select>
<?php endif; ?>
	                                        </div>
	                                        <div class="col-12 col-md-6">
	                                            <label class="form-label fw-bold" for="horse-field-qualification_id">Qualification</label>
	                                            <?php echo $horseFieldWarning('qualification_id'); ?>
<select class="form-select<?php echo isset($horseDetailsErrors['qualification_id']) ? ' is-invalid' : ''; ?>" name="qualification_id" <?php echo $horseFieldAttributes('qualification_id'); ?> <?php echo $horseDetailsRequired ? 'required' : ''; ?>>
	                                                <option value="">Select...</option>
	                                                <?php foreach ($horseQualifications as $hq): if (in_array(strtolower(trim((string)($hq['name'] ?? ''))), ['platinum', 'diamond'], true)) continue; ?>
	                                                    <option value="<?php echo (int)($hq['id'] ?? 0); ?>" <?php echo ((int)($horseDetails['qualification_id'] ?? 0) === (int)($hq['id'] ?? 0)) ? 'selected' : ''; ?>>
	                                                        <?php echo h($hq['name'] ?? ''); ?>
	                                                    </option>
	                                                <?php endforeach; ?>
	                                            </select>
	                                        </div>
	                                        <div class="col-12 col-md-6">
	                                            <label class="form-label fw-bold" for="horse-field-year_of_birth">Year of birth</label>
	                                            <?php if (!empty($horseDetailsReadOnly)): ?>
<div class="form-control-plaintext border-bottom"><?php echo h((string)($horseDetails['year_of_birth'] ?? '') ?: '—'); ?></div>
<?php else: ?>
<?php echo $horseFieldWarning('year_of_birth'); ?>
<input class="form-control<?php echo isset($horseDetailsErrors['year_of_birth']) ? ' is-invalid' : ''; ?>" type="number" name="year_of_birth" <?php echo $horseFieldAttributes('year_of_birth'); ?> <?php echo $horseDetailsRequired ? 'required' : ''; ?> min="1980" value="<?php echo h($horseDetails['year_of_birth'] ?? ''); ?>">
<?php endif; ?>
	                                        </div>
	                                        <div class="col-12 col-md-6">
	                                            <label class="form-label fw-bold" for="horse-field-passport_number">Passport number</label>
	                                            <?php if (!empty($horseDetailsReadOnly)): ?>
<div class="form-control-plaintext border-bottom"><?php echo h((string)($horseDetails['passport_number'] ?? '') ?: '—'); ?></div>
<?php else: ?>
<?php echo $horseFieldWarning('passport_number'); ?>
<input class="form-control<?php echo isset($horseDetailsErrors['passport_number']) ? ' is-invalid' : ''; ?>" name="passport_number" <?php echo $horseFieldAttributes('passport_number'); ?> <?php echo $horseDetailsRequired ? 'required' : ''; ?> value="<?php echo h($horseDetails['passport_number'] ?? ''); ?>" maxlength="32">
<?php endif; ?>
	                                        </div>
<div class="col-12 col-md-6">
<label class="form-label fw-bold" for="horse-field-owner_name">Owner name</label>
<?php if (!empty($horseDetailsReadOnly)): ?>
<div class="form-control-plaintext border-bottom"><?php echo h((string)($horseDetails['owner_name'] ?? '') ?: '—'); ?></div>
<?php else: ?>
<?php echo $horseFieldWarning('owner_name'); ?>
<input class="form-control<?php echo isset($horseDetailsErrors['owner_name']) ? ' is-invalid' : ''; ?>" name="owner_name" <?php echo $horseFieldAttributes('owner_name'); ?> maxlength="255" <?php echo $horseDetailsRequired ? 'required' : ''; ?> value="<?php echo h($horseDetails['owner_name'] ?? ''); ?>">
<?php endif; ?>
</div>
