<?php
namespace Opencart\Admin\Controller\Extension\WebpixOptimizer\Module;

class WebpixOptimizer extends \Opencart\System\Engine\Controller {
    private array $error = [];

    public function index(): void {
        $this->load->language('extension/webpix_optimizer/module/webpix_optimizer');
        $this->document->setTitle($this->language->get('heading_title'));
        $this->repairPermissions();
        $this->ensureEvents();

        $data['breadcrumbs'] = [];
        $data['breadcrumbs'][] = [
            'text' => $this->language->get('text_home'),
            'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
        ];
        $data['breadcrumbs'][] = [
            'text' => $this->language->get('text_extension'),
            'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module')
        ];
        $data['breadcrumbs'][] = [
            'text' => $this->language->get('heading_title'),
            'href' => $this->url->link('extension/webpix_optimizer/module/webpix_optimizer', 'user_token=' . $this->session->data['user_token'])
        ];

        $data['save'] = $this->url->link('extension/webpix_optimizer/module/webpix_optimizer.save', 'user_token=' . $this->session->data['user_token']);
        $data['back'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module');
        $data['button_save'] = $this->language->get('button_save');
        $data['button_back'] = $this->language->get('button_back');

        foreach ($this->fields() as $field) {
            $key = 'module_webpix_optimizer_' . $field;
            $data[$key] = $this->config->get($key);
        }

        foreach ($this->defaults() as $key => $value) {
            if ($data[$key] === null || $data[$key] === '') {
                $data[$key] = $value;
            }
        }

        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');

        $this->response->setOutput($this->load->view('extension/webpix_optimizer/module/webpix_optimizer', $data));
    }

    public function save(): void {
        $this->load->language('extension/webpix_optimizer/module/webpix_optimizer');
        $json = [];

        if (!$this->user->hasPermission('modify', 'extension/webpix_optimizer/module/webpix_optimizer')) {
            $json['error'] = $this->language->get('error_permission');
        }

        if (!$json) {
            $this->load->model('setting/setting');
            $post = $this->normalizePostData($this->request->post);
            $this->model_setting_setting->editSetting('module_webpix_optimizer', $post);
            $this->ensureEvents();
            $json['success'] = $this->language->get('text_success');
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    public function install(): void {
        $this->repairPermissions();
        $this->ensureEvents();
    }

    public function uninstall(): void {
        $this->load->model('setting/event');
        $this->deleteEvents();
        $this->load->model('setting/setting');
        $this->model_setting_setting->deleteSetting('module_webpix_optimizer');
    }

    private function ensureEvents(): void {
        $this->load->model('setting/event');
        $this->deleteEvents();

        // Primary: all views after render (HTML is ready)
        $events = [
            [
                'code'        => 'webpix_optimizer_rewrite_views',
                'description' => 'WebPix Optimizer frontend view rewriting',
                'trigger'     => 'catalog/view/*/after',
                'action'      => 'extension/webpix_optimizer/module/webpix_optimizer.rewrite',
                'status'      => 1,
                'sort_order'  => 9999
            ],
            // Fallbacks for themes / OC builds where wildcard matching is unreliable
            [
                'code'        => 'webpix_optimizer_rewrite_header',
                'description' => 'WebPix Optimizer header view rewriting',
                'trigger'     => 'catalog/view/common/header/after',
                'action'      => 'extension/webpix_optimizer/module/webpix_optimizer.rewrite',
                'status'      => 1,
                'sort_order'  => 9999
            ],
            [
                'code'        => 'webpix_optimizer_rewrite_footer',
                'description' => 'WebPix Optimizer footer view rewriting',
                'trigger'     => 'catalog/view/common/footer/after',
                'action'      => 'extension/webpix_optimizer/module/webpix_optimizer.rewrite',
                'status'      => 1,
                'sort_order'  => 9999
            ],
            [
                'code'        => 'webpix_optimizer_rewrite_home',
                'description' => 'WebPix Optimizer home view rewriting',
                'trigger'     => 'catalog/view/common/home/after',
                'action'      => 'extension/webpix_optimizer/module/webpix_optimizer.rewrite',
                'status'      => 1,
                'sort_order'  => 9999
            ],
            [
                'code'        => 'webpix_optimizer_rewrite_product',
                'description' => 'WebPix Optimizer product view rewriting',
                'trigger'     => 'catalog/view/product/product/after',
                'action'      => 'extension/webpix_optimizer/module/webpix_optimizer.rewrite',
                'status'      => 1,
                'sort_order'  => 9999
            ],
            [
                'code'        => 'webpix_optimizer_rewrite_category',
                'description' => 'WebPix Optimizer category view rewriting',
                'trigger'     => 'catalog/view/product/category/after',
                'action'      => 'extension/webpix_optimizer/module/webpix_optimizer.rewrite',
                'status'      => 1,
                'sort_order'  => 9999
            ]
        ];

        foreach ($events as $data) {
            try {
                $this->model_setting_event->addEvent($data);
            } catch (\Throwable $e) {
                // ignore single event insert failures
            }
        }
    }

    private function repairPermissions(): void {
        $this->load->model('user/user_group');

        foreach (['access', 'modify'] as $type) {
            $this->model_user_user_group->addPermission(
                $this->user->getGroupId(),
                $type,
                'extension/webpix_optimizer/module/webpix_optimizer'
            );
        }
    }

    private function deleteEvents(): void {
        $codes = [
            'webpix_optimizer_rewrite_views',
            'webpix_optimizer_rewrite_controllers',
            'webpix_optimizer_rewrite_header',
            'webpix_optimizer_rewrite_footer',
            'webpix_optimizer_rewrite_home',
            'webpix_optimizer_rewrite_product',
            'webpix_optimizer_rewrite_category'
        ];

        foreach ($codes as $code) {
            if (method_exists($this->model_setting_event, 'deleteEventByCode')) {
                $this->model_setting_event->deleteEventByCode($code);
            }
        }
    }

    private function normalizePostData(array $post): array {
        foreach ($this->boolFields() as $field) {
            $key = 'module_webpix_optimizer_' . $field;
            $post[$key] = !empty($post[$key]) ? 1 : 0;
        }

        foreach (['custom_hostname', 'cloud_name', 'secret_key', 'secret_pin', 'encrypt_key'] as $field) {
            $key = 'module_webpix_optimizer_' . $field;
            $post[$key] = isset($post[$key]) ? trim((string)$post[$key]) : '';
        }

        $post['module_webpix_optimizer_quality'] = max(1, min(100, (int)($post['module_webpix_optimizer_quality'] ?? 75)));

        if (!in_array($post['module_webpix_optimizer_format'] ?? '', ['webp', 'avif', 'jpeg'], true)) {
            $post['module_webpix_optimizer_format'] = 'webp';
        }

        if (!in_array($post['module_webpix_optimizer_resize_mode'] ?? '', ['default', 'fit', 'fill', 'auto'], true)) {
            $post['module_webpix_optimizer_resize_mode'] = 'default';
        }

        if (!in_array($post['module_webpix_optimizer_font_display'] ?? '', ['swap', 'optional'], true)) {
            $post['module_webpix_optimizer_font_display'] = 'swap';
        }

        return $post;
    }

    private function fields(): array {
        return [
            'status', 'custom_cdn', 'custom_hostname', 'cloud_name', 'secret_key', 'secret_pin', 'encrypt_key',
            'optimize_images', 'secure_images', 'auto_dimensions', 'responsive_srcset', 'listing_lcp', 'quality', 'format',
            'resize_mode', 'optimize_svg', 'optimize_css', 'secure_css', 'optimize_js', 'secure_js',
            'optimize_fonts', 'font_display', 'force_font_display'
        ];
    }

    private function boolFields(): array {
        return [
            'status', 'custom_cdn', 'optimize_images', 'secure_images', 'auto_dimensions', 'responsive_srcset', 'listing_lcp',
            'optimize_svg', 'optimize_css', 'secure_css', 'optimize_js', 'secure_js', 'optimize_fonts',
            'force_font_display'
        ];
    }

    private function defaults(): array {
        return [
            'module_webpix_optimizer_optimize_images' => 1,
            'module_webpix_optimizer_secure_images' => 1,
            'module_webpix_optimizer_auto_dimensions' => 1,
            'module_webpix_optimizer_responsive_srcset' => 1,
            'module_webpix_optimizer_listing_lcp' => 1,
            'module_webpix_optimizer_quality' => 75,
            'module_webpix_optimizer_format' => 'webp',
            'module_webpix_optimizer_resize_mode' => 'default',
            'module_webpix_optimizer_optimize_svg' => 1,
            'module_webpix_optimizer_secure_css' => 1,
            'module_webpix_optimizer_secure_js' => 1,
            'module_webpix_optimizer_font_display' => 'swap',
            'module_webpix_optimizer_force_font_display' => 1
        ];
    }
}
