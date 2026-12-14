<?php
defined('BASEPATH') OR exit('No direct script access allowed');
?>
<div class="modal fade" id="orderLifecycleModal" tabindex="-1" role="dialog" aria-labelledby="orderLifecycleModalLabel" aria-hidden="true">
	<div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
		<div class="modal-content">
			<div class="modal-header">
				<h5 class="modal-title" id="orderLifecycleModalLabel"><?php echo t('lifecycle_title'); ?></h5>
				<button type="button" class="close" data-dismiss="modal" aria-label="Close">
					<span aria-hidden="true">&times;</span>
				</button>
			</div>
			<div class="modal-body" id="orderLifecycleModalBody">
				<p class="text-center text-muted py-3 mb-0"><?php echo t('app_loading'); ?></p>
			</div>
		</div>
	</div>
</div>
