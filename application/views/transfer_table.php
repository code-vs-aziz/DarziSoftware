<?php
	ob_Start();
$this->load->helper('ui');
 
 	$this->load->view('Head');
 $this->load->view('Header');
	
 
  
?>
<body class="erp-app dt-example">
    <div class="page-wrapper">
        <!-- HEADER MOBILE-->
      <div class="transfer-table-page">
            <!-- MAIN CONTENT-->
            <div class="main-content transfer-table-page">
                <div  >
                    <div class="container-fluid" style="padding-left:0px !important">
						 
						<?php
						$this->load->helper('flash');
						$this->load->view('partials/success_alert', array('success_default' => t('app_saved_success')));
						$transfer_flash_err = app_take_flash('transfer_error');
						$transfer_flash_ok = app_take_flash('bulk_transfer_count');
						// Success wins — never show both (double-submit leftovers).
						if ($transfer_flash_ok !== NULL && $transfer_flash_ok !== '' && $transfer_flash_ok !== FALSE) {
							$transfer_flash_err = NULL;
						}
						?>
						<?php if ($transfer_flash_err !== NULL && $transfer_flash_err !== '') { ?>
						<div class="alert alert-danger" role="alert" data-flash-once="1">
							<?php echo esc_html((string) $transfer_flash_err); ?>
						</div>
						<?php } ?>
						<?php if ($transfer_flash_ok !== NULL && $transfer_flash_ok !== '' && $transfer_flash_ok !== FALSE) { ?>
						<div class="alert alert-success" role="alert" data-flash-once="1">
							<?php echo sprintf(t('transfer_bulk_transfer_done'), (int) $transfer_flash_ok); ?>
						</div>
						<?php } ?>
                     	<div class="col-md-14">
                                <div class="card" style="background-image: url('images/bg.png'); background-repeat: no-repeat;">
                                   <!-- <div class="card-header">Employee Form</div> -->
                                    <div class="card-body">
                                    <div class="card-title">
                                            <h5 class="text-center"><?php
											$pending_dept = strtoupper(trim((string) (isset($DEPT) ? $DEPT : $this->uri->segment(3))));
											if ($pending_dept === '') {
												$pending_dept = strtoupper(trim((string) $this->uri->segment(4)));
											}
											echo esc_html(in_array($pending_dept, array('HO', 'CUT', 'HO2', 'STIT'), TRUE)
												? transfer_pending_title($pending_dept)
												: t('transfer_order_heading'));
											?></h5>
                                        </div>
                                        <hr>
									<section>
			<?php $show_bulk_transfer = ($DEPT === 'CUT' || $DEPT === 'STIT'); ?>
			<?php if ($show_bulk_transfer) { ?>
			<form id="bulk-transfer-form" method="post" action="<?php echo site_url('Transfer/transfer_process_bulk'); ?>" data-no-ajax="true" style="margin-bottom:10px;" class="form-inline"
				data-bulk-enabled="1"
				data-confirm-msg="<?php echo esc_html($DEPT === 'STIT' ? t('transfer_bulk_transfer_confirm_stit') : t('transfer_bulk_transfer_confirm')); ?>"
				data-none-msg="<?php echo esc_html(t('transfer_bulk_transfer_none')); ?>">
				<input type="hidden" name="dept" value="<?php echo esc_html($DEPT); ?>">
				<input type="hidden" name="list_from" value="<?php echo esc_html($this->uri->segment(3)); ?>">
				<input type="hidden" name="transfer_items" id="transfer_items_json" value="">
				<button type="button" id="bulk-transfer-btn" class="btn btn-success dz-btn--filled btn-sm mb-2"><?php echo t('transfer_bulk_transfer'); ?></button>
			</form>
			<?php } ?>
			<div class="demo-html"></div>
			<table id="example" class="display nowrap" style="width:100%" data-transfer-table="1"
				data-ssp="1"
				data-ssp-url="<?php echo esc_attr(isset($transfer_ssp_url) ? $transfer_ssp_url : ''); ?>"
				data-dept="<?php echo esc_attr($DEPT); ?>"
				data-bulk="<?php echo $show_bulk_transfer ? '1' : '0'; ?>"
				data-list-from="<?php echo esc_attr(isset($transfer_list_from) ? $transfer_list_from : (string) $this->uri->segment(3)); ?>">
			<thead>
					<tr>
						<?php if ($show_bulk_transfer) { ?><th class="tt-col-check"><input type="checkbox" id="select-all-transfer" title="<?php echo esc_html(t('transfer_bulk_transfer_select_page')); ?>"></th><?php } ?>
						<th>Order #</th>
						<th>Employee</th>
						<th>Entry Date</th>
						<th>Return Date</th>
						<th>Phone</th>
						<th>Customer</th>
						<th>Naap No</th>
						<th>Remarks</th>
						
						<th> View</th>
						<th> Transfer</th>
						<th> Return</th>
						 
						 
				 
					 
					</tr>
				</thead>
				<tbody>
				</tbody>
				 
			</table>
			 
	</section>
                      </div>
          <?php
  /*include('footer.php'); */
 ?>
                     
                    </div>
                </div>
            </div>
            <!-- END MAIN CONTENT-->
            <!-- END PAGE CONTAINER-->
        </div>

    </div>

<style>
/* Transfer pending lists (HO / CUT / HO2 / STIT): bold + larger all columns */
.transfer-table-page table.dataTable#example thead th,
.transfer-table-page #example thead th {
	white-space: nowrap !important;
	vertical-align: middle;
	font-weight: 700 !important;
}
.transfer-table-page table.dataTable#example tbody td,
.transfer-table-page #example tbody td,
.transfer-table-page #example tbody td span,
.transfer-table-page #example tbody td .urd,
.transfer-table-page #example tbody td .tt-date,
.transfer-table-page #example tbody td .tt-remarks {
	font-weight: 700 !important;
	font-size: 1.12rem !important;
	vertical-align: middle;
}
.transfer-table-page #example thead th.tt-col-check,
.transfer-table-page #example tbody td.tt-col-check,
.transfer-table-page .dataTables_scrollHead th.tt-col-check,
.transfer-table-page .dataTables_wrapper th.tt-col-check {
	width: 2.75rem;
	text-align: center;
	vertical-align: middle;
}
/* scrollX clones thead outside #example — style both body + header checkboxes */
.transfer-table-page #example input[type="checkbox"].bulk-transfer-cb,
.transfer-table-page #example #select-all-transfer,
.transfer-table-page .dataTables_scrollHead input[type="checkbox"],
.transfer-table-page .dataTables_wrapper #select-all-transfer,
.transfer-table-page input[type="checkbox"].bulk-transfer-cb {
	width: 1.65rem !important;
	height: 1.65rem !important;
	min-width: 1.65rem !important;
	min-height: 1.65rem !important;
	margin: 0;
	cursor: pointer;
	accent-color: #0d6efd;
	transform: scale(1.15);
	transform-origin: center center;
	-webkit-appearance: checkbox;
	appearance: auto;
}
.transfer-table-page #example .tt-date {
	white-space: nowrap !important;
	display: inline-block;
	min-width: 6.75rem;
}
.transfer-table-page #example .tt-remarks,
.transfer-table-page #example td.tt-remarks-cell {
	font-weight: 700 !important;
	font-size: 1.15rem !important;
	line-height: 1.45;
}
.transfer-table-page #example tbody td:nth-child(1),
.transfer-table-page #example tbody td.tt-col-check {
	white-space: nowrap !important;
}
</style>
</body>

</html>
<!-- end document-->
