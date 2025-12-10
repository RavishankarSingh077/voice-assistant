<div id="page-content" class="page-wrapper pb0 clearfix">
    <h4 class="title_fasc mb-3"><?php echo app_lang("leads"); ?></h4>
    <ul class="nav nav-tabs title" role="tablist">
        <?php echo view("leads/tabs", array("active_tab" => "leads_kanban")); ?>
        <div class="tab-title clearfix no-border">
            <div class="title-button-group">
                <?php echo modal_anchor(get_uri("labels/modal_form"), "<i  class='fi fi-rr-tags icon-16'></i> " . app_lang('manage_labels'), array("class" => "btn btn-default outline-btn", "title" => app_lang('manage_labels'), "data-post-type" => "client")); ?>
                <?php echo modal_anchor(get_uri("leads/import_modal_form"), "<i  class='fi fi-rr-cloud-upload icon-16'></i> " . app_lang('import_leads'), array("class" => "btn btn-default sr-btn", "title" => app_lang('import_leads'))); ?>
                <?php echo modal_anchor(get_uri("leads/modal_form"), "<i class='fi fi-rr-plus-hexagon icon-16'></i> " . app_lang('add_lead'), array("class" => "btn btn-default pr-btn", "title" => app_lang('add_lead'))); ?>
            </div>
        </div>
    </ul>
    <div class="leads-kanban-view">
        <div class="card">
            <div class="bg-white">
                <div id="kanban-filters"></div>
            </div>

            <div id="load-kanban"></div>
        </div>
    </div>
</div>

<script>
    $(document).ready(function() {
        window.scrollToKanbanContent = true;
    });
</script>

<?php echo view("leads/kanban/all_leads_kanban_helper_js"); ?>