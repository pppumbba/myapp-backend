<?php

use App\Models\Customer;
use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\Role;
use App\Models\SiteRelease;
use App\Models\User;
use App\Models\Widget;
use App\Support\CustomerSchema;
use App\Support\SiteChecks;
use App\Support\Sites;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A demo website for a fictional two-studio hair salon, "Juniper Row Salon", built only from
 * metas (tables: 2026_12_04_000023_create_salon_site_tables). Laid out like a neighbourhood
 * salon site: a banner with Book now, service cards, the price menu, the team, both studios
 * with their hours, a newsletter sign-up and a booking request form.
 *
 *   /             Home       banner (Book now), photo, services, about, team, studios, newsletter
 *   /services     Services   price menu: haircuts, colour, styling, treatments (tables)
 *   /about        About      who we are, what we care about
 *   /team         Team       the stylists and colourists (first names and roles only)
 *   /locations    Locations  both studios: address, phone, hours (tabs), questions
 *   /book         Book       the booking request form
 *   /policies     Policies   booking, lateness, cancellation, gift cards (footer only)
 *
 * The booking and newsletter forms are public; a booking tells administrators. No reviews,
 * quotes or awards on purpose: the salon is fictional. Look Loom, header banner, footer columns,
 * no theme, no social links. Photos from Wikimedia Commons are credited in the footer.
 *
 * Pages are published as the first administrator, linked pages first; publishing stops on any
 * floor or reflex finding, so the migration fails rather than putting out a page the checks refuse.
 */
return new class extends Migration
{
    private const SITE = 'site_salon';

    private const PHOTOS = [
        'floor' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/2/22/Hair_salon_-_Arlington%2C_MA.jpg/1920px-Hair_salon_-_Arlington%2C_MA.jpg',
        'basins' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/e/e5/Inside_the_Hair_Salon_%285577833869%29.jpg/1920px-Inside_the_Hair_Salon_%285577833869%29.jpg',
    ];

    private const SERVICES = ['Haircut', 'Clipper cut', 'Fringe trim', 'Single process colour', 'Highlights', 'Balayage', 'Gloss', 'Blow-dry', 'Updo or event styling', 'Bond repair treatment', 'Scalp treatment', 'Not sure yet: a consultation'];

    private const STUDIOS = ['Canal Street', 'Hillside'];

    private const STYLISTS = ['No preference', 'Ines', 'Theo', 'Marisol', 'Rowan', 'Priya', 'Calum', 'Juno', 'Dev', 'Ada'];

    /** @var array<string, int> */
    private array $types = [];

    private int $order = 0;

    public function up(): void
    {
        if (! Schema::hasTable('salon_bookings')) {
            return;
        }
        $this->types = DB::table('meta_types')->pluck('id', 'code')->all();
        // A database without the meta types (a fresh test database) has nothing to build on.
        if (array_diff(['datagrid', 'form', 'notification', 'page', 'website', 'widget'], array_keys($this->types))) {
            return;
        }

        // Sites claims the domain for the current customer: the one whose schema this is.
        $customer = Customer::where('schema_name', config('database.connections.customer.database'))->first();
        if (! $customer) {
            return;
        }
        CustomerSchema::run($customer, fn () => DB::transaction(fn () => $this->build()));
    }

    private function build(): void
    {
        [$booking, $bookings] = $this->bookingMetas();
        $newsletter = $this->newsletterMetas();
        $this->notification('salon_notify_booking', 'New salon booking request', $booking, $bookings,
            'Booking request from {name}', '{service} at {location} with {stylist}, {preferred_date} ({preferred_time}). {email} {phone}');

        $site = Meta::updateOrCreate(['code' => self::SITE], [
            'name' => 'Juniper Row Salon website',
            'type_id' => $this->types['website'],
            'description' => 'The demo website of Juniper Row Salon, a fictional hair salon with two studios: services, team, locations and booking.',
            'is_active' => true,
        ]);

        $pages = $this->pages($booking, $newsletter);
        $admin = $this->admin() ?? new User;

        Sites::save($site, [
            'site' => [
                'title' => 'Juniper Row Salon',
                'tagline' => 'Haircuts and colour, two studios',
                'description' => 'Juniper Row is a neighbourhood hair salon with studios on Canal Street and in Hillside: cuts, colour, styling and treatments.',
                'theme_meta_id' => null,
                'look' => 'loom',
                'brand_accent' => false,
                'header' => 'banner',
                'announcement' => 'Now taking bookings at both studios',
                'footer_style' => 'columns',
                'footer' => "Juniper Row Salon · 41 Canal Street and 9 Hillside Parade, Harborview\nA demo website for a fictional salon.\nPhotographs: Daderot (CC0) and johnrosman (CC BY 2.0), Wikimedia Commons",
                'lang' => 'en',
                'social' => [],
            ],
            'domains' => [['host' => 'salon.test', 'is_primary' => true]],
            'pages' => [
                ['label' => 'Home', 'slug' => '', 'page_meta_id' => $pages['home']->id, 'in_menu' => false, 'in_footer' => true,
                    'title' => 'Juniper Row Salon · Haircuts and colour in Harborview',
                    'description' => 'A neighbourhood hair salon with two studios in Harborview. See the services and prices, meet the team and ask for a booking.'],
                ['label' => 'Services', 'slug' => 'services', 'page_meta_id' => $pages['services']->id, 'in_menu' => true, 'in_footer' => true,
                    'title' => 'Services and prices · Juniper Row Salon',
                    'description' => 'Haircuts, colour, styling and treatments at Juniper Row Salon, with prices for each.'],
                ['label' => 'About', 'slug' => 'about', 'page_meta_id' => $pages['about']->id, 'in_menu' => true, 'in_footer' => true,
                    'title' => 'About Juniper Row Salon',
                    'description' => 'Who we are: a small team of stylists and colourists who care about good cuts, honest advice and less waste.'],
                ['label' => 'Team', 'slug' => 'team', 'page_meta_id' => $pages['team']->id, 'in_menu' => true, 'in_footer' => true,
                    'title' => 'Our team · Juniper Row Salon',
                    'description' => 'Meet the stylists and colourists at Juniper Row Salon and what each of them does best.'],
                ['label' => 'Locations', 'slug' => 'locations', 'page_meta_id' => $pages['locations']->id, 'in_menu' => true, 'in_footer' => true,
                    'title' => 'Our studios · Juniper Row Salon',
                    'description' => 'Find the Canal Street and Hillside studios of Juniper Row Salon, with their opening hours.'],
                ['label' => 'Book now', 'slug' => 'book', 'page_meta_id' => $pages['book']->id, 'in_menu' => true, 'in_footer' => true,
                    'title' => 'Book an appointment · Juniper Row Salon',
                    'description' => 'Ask for an appointment at Juniper Row Salon. Pick a service, a studio and a day; we confirm by email.'],
                ['label' => 'Policies', 'slug' => 'policies', 'page_meta_id' => $pages['policies']->id, 'in_menu' => false, 'in_footer' => true,
                    'title' => 'Salon policies · Juniper Row Salon',
                    'description' => 'Booking, late arrivals, cancellations, gift cards and redos at Juniper Row Salon.'],
            ],
        ], $admin);

        $this->publish($site->refresh());
    }

    public function down(): void
    {
        DB::transaction(function () {
            $site = DB::table('metas')->where('code', self::SITE)->value('id');
            if ($site) {
                DB::table('site_releases')->where('site_meta_id', $site)->delete();
                DB::table('site_domains')->where('site_meta_id', $site)->delete();
                DB::table('site_visits')->where('site_meta_id', $site)->delete();
            }
            $ids = DB::table('metas')->where('code', 'like', 'site\_salon%')->orWhere('code', 'like', 'salon\_%')->pluck('id');
            DB::table('meta_notification_map')->whereIn('notification_id', $ids)->orWhereIn('meta_id', $ids)->delete();
            DB::table('meta_meta_map')->whereIn('src_meta_id', $ids)->orWhereIn('trg_meta_id', $ids)->delete();
            DB::table('meta_params')->whereIn('main_meta_id', $ids)->delete();
            DB::table('meta_params')->whereIn('ref_meta_id', $ids)->update(['ref_meta_id' => null]);
            DB::table('metas')->whereIn('ref_meta_id', $ids)->update(['ref_meta_id' => null]);
            DB::table('metas')->whereIn('id', $ids)->delete();
        });
    }

    /** @return array{0: Meta, 1: Meta} the public booking request form and the admins' grid of requests */
    private function bookingMetas(): array
    {
        $form = Meta::updateOrCreate(['code' => 'salon_booking_form'], [
            'name' => 'Booking request',
            'type_id' => $this->types['form'],
            'table_name' => 'salon_bookings',
            'description' => 'Tell us what you would like and when. We confirm the time by email.',
            'is_active' => true,
            'is_public' => true,
        ]);
        $grid = Meta::updateOrCreate(['code' => 'salon_bookings_grid'], [
            'name' => 'Salon booking requests',
            'type_id' => $this->types['datagrid'],
            'table_name' => 'salon_bookings',
            'description' => 'Booking requests sent from the Juniper Row Salon website.',
            'is_active' => true,
        ]);
        $select = fn (array $options, bool $required = true) => ['render_type' => 'select', 'is_required' => $required, 'json_config' => ['options' => $options]];
        foreach ([$form, $grid] as $meta) {
            $isGrid = $meta === $grid;
            $rows = [
                ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
                ['service', 'Service', 'string', $select(self::SERVICES) + ['is_criteria' => $isGrid]],
                ['location', 'Studio', 'string', $select(self::STUDIOS) + ['is_criteria' => $isGrid]],
                ['stylist', 'Stylist', 'string', $select(self::STYLISTS, false) + ['default_value' => 'No preference', 'is_criteria' => $isGrid]],
                ['preferred_date', 'Preferred day', 'date', ['is_required' => true, 'is_criteria' => $isGrid]],
                ['preferred_time', 'Time of day', 'string', $select(['Morning', 'Afternoon', 'Evening'])],
                ['name', 'Your name', 'string', ['is_required' => true, 'is_criteria' => $isGrid]],
                ['email', 'Email', 'string', ['is_required' => true, 'render_type' => 'email', 'is_criteria' => $isGrid]],
                ['phone', 'Phone', 'string', []],
                ['first_visit', 'First time with us?', 'string', $select(['Yes', 'No'], false)],
                ['notes', 'Anything we should know', 'string', ['render_type' => 'textarea']],
            ];
            if ($isGrid) {
                $rows[] = ['created_at', 'Sent', 'datetime', []];
            }
            $this->params($meta, $rows);
        }

        return [$form, $grid];
    }

    /** The public newsletter sign-up form; the admins' grid of sign-ups is made alongside it. */
    private function newsletterMetas(): Meta
    {
        $form = Meta::updateOrCreate(['code' => 'salon_newsletter_form'], [
            'name' => 'Newsletter sign-up',
            'type_id' => $this->types['form'],
            'table_name' => 'salon_newsletter',
            'description' => 'News, openings and the odd offer, about once a month.',
            'is_active' => true,
            'is_public' => true,
        ]);
        $grid = Meta::updateOrCreate(['code' => 'salon_newsletter_grid'], [
            'name' => 'Salon newsletter sign-ups',
            'type_id' => $this->types['datagrid'],
            'table_name' => 'salon_newsletter',
            'description' => 'Email addresses signed up on the Juniper Row Salon website.',
            'is_active' => true,
        ]);
        foreach ([$form, $grid] as $meta) {
            $rows = [
                ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
                ['email', 'Email', 'string', ['is_required' => true, 'render_type' => 'email', 'is_criteria' => $meta === $grid]],
                ['name', 'First name', 'string', []],
            ];
            if ($meta === $grid) {
                $rows[] = ['created_at', 'Signed up', 'datetime', []];
            }
            $this->params($meta, $rows);
        }

        return $form;
    }

    /** Tells administrators when a visitor sends one of the site's forms. */
    private function notification(string $code, string $name, Meta $form, Meta $grid, string $title, string $body): void
    {
        $meta = Meta::updateOrCreate(['code' => $code], [
            'name' => $name,
            'type_id' => $this->types['notification'],
            'description' => "Tells administrators when a visitor sends \"{$form->name}\" on the Juniper Row Salon website.",
            'json_config' => [
                'event' => 'created',
                'source_meta_id' => $form->id,
                'kind' => 'info',
                'title' => $title,
                'body' => $body,
                'link_meta_id' => $grid->id,
                'link_record' => false,
                'exclude_actor' => true,
            ],
            'is_active' => true,
        ]);
        MetaParam::where('main_meta_id', $meta->id)->delete();
        MetaParam::create(['main_meta_id' => $meta->id, 'order_number' => 1, 'field_path' => 'admin', 'param_name' => 'admin', 'data_type' => 'role', 'is_show' => true]);
    }

    /** @return array<string, Meta> the page metas with their widgets, by key */
    private function pages(Meta $booking, Meta $newsletter): array
    {
        $p = [];

        $p['home'] = $this->page('salon_page_home', 'Home');
        $this->place($p['home'], 'hero', 12, [
            'title' => 'Good hair, close to home',
            'subtitle' => 'Cuts, colour and styling at two neighbourhood studios, Canal Street and Hillside.',
            'button_label' => 'Book now',
            'url' => '/book',
            'tone' => 'light',
        ]);
        $this->place($p['home'], 'button', 12, ['label' => 'See services and prices', 'url' => '/services', 'style' => 'secondary', 'align' => 'left']);
        $this->place($p['home'], 'photo', 12, ['src' => self::PHOTOS['floor'], 'alt' => 'A long salon floor with tan leather styling chairs on dark wooden boards, mirrors on the left and shelves of hair products on the right', 'caption' => 'Our Canal Street studio, before the first appointment of the day.', 'ratio' => '21:9', 'focus' => 'center']);
        $this->place($p['home'], 'links', 12, ['title' => 'Our services', 'items' => [
            ['label' => 'Haircuts', 'description' => 'Precision cuts, clipper work and quick fringe trims.', 'url' => '/services'],
            ['label' => 'Colour', 'description' => 'All-over colour, highlights, balayage and gloss.', 'url' => '/services'],
            ['label' => 'Styling', 'description' => 'Blow-dries and updos for nights out and big days.', 'url' => '/services'],
            ['label' => 'Treatments', 'description' => 'Bond repair and scalp care for hair that needs a rest.', 'url' => '/services'],
        ]]);
        $this->place($p['home'], 'heading', 12, ['text' => 'About us', 'subtitle' => 'A small salon that knows your name.', 'size' => 'medium']);
        $this->place($p['home'], 'text', 12, ['text' => "Juniper Row started as one chair above a bookshop and grew into two studios. We still work the same way: a proper consultation first, honest advice, and a cut you can look after at home.\n\nThe walls show work by local artists, and our colour bar mixes only what each appointment needs."]);
        $this->place($p['home'], 'button', 12, ['label' => 'More about us', 'url' => '/about', 'style' => 'link', 'align' => 'left']);
        $this->place($p['home'], 'list', 12, ['title' => 'Our team', 'columns' => '3', 'items' => [
            ['title' => 'Ines', 'text' => 'Founder and senior stylist'],
            ['title' => 'Theo', 'text' => 'Colour director'],
            ['title' => 'Marisol', 'text' => 'Curly hair specialist'],
        ]]);
        $this->place($p['home'], 'button', 12, ['label' => 'Meet the whole team', 'url' => '/team', 'style' => 'link', 'align' => 'left']);
        $this->place($p['home'], 'list', 12, ['title' => 'Our studios', 'columns' => '2', 'items' => [
            ['title' => 'Canal Street', 'text' => '41 Canal Street, Harborview · +1 555 0141 · Tuesday to Saturday'],
            ['title' => 'Hillside', 'text' => '9 Hillside Parade, Harborview · +1 555 0109 · Wednesday to Sunday'],
        ]]);
        $this->place($p['home'], 'button', 12, ['label' => 'Opening hours and directions', 'url' => '/locations', 'style' => 'link', 'align' => 'left']);
        $this->place($p['home'], 'webform', 12, [
            'meta_id' => $newsletter->id,
            'title' => 'Join our newsletter',
            'subtitle' => 'News, openings and the odd offer, about once a month.',
            'submit_label' => 'Sign me up',
            'done_text' => 'You are on the list. Watch your inbox.',
        ]);

        $p['services'] = $this->page('salon_page_services', 'Services');
        $this->place($p['services'], 'heading', 12, ['text' => 'Services and prices', 'subtitle' => 'Every appointment starts with a short consultation.', 'size' => 'large']);
        $this->place($p['services'], 'photo', 12, ['src' => self::PHOTOS['basins'], 'alt' => 'Two black hair-washing basins with chrome taps set into a wooden counter', 'caption' => 'Every cut starts with a wash and a head massage.', 'ratio' => '16:9', 'focus' => 'center']);
        $this->place($p['services'], 'table', 12, [
            'title' => 'Haircuts',
            'rows' => "Service | Time | Price\nHaircut, wash and style | 60 min | from \$75\nClipper cut | 30 min | from \$45\nFringe trim | 15 min | \$15\nChildren under 12 | 30 min | \$35",
        ]);
        $this->place($p['services'], 'table', 12, [
            'title' => 'Colour',
            'rows' => "Service | Time | Price\nSingle process colour | 90 min | from \$110\nPartial highlights | 2 hours | from \$150\nFull highlights | 2½ hours | from \$190\nBalayage | 3 hours | from \$240\nGloss or toner | 30 min | \$55",
            'note' => 'New colour clients need a patch test at least 48 hours before.',
        ]);
        $this->place($p['services'], 'table', 12, [
            'title' => 'Styling',
            'rows' => "Service | Time | Price\nBlow-dry | 45 min | \$55\nCurls or waves | 45 min | \$60\nUpdo or event styling | 75 min | from \$95",
        ]);
        $this->place($p['services'], 'table', 12, [
            'title' => 'Treatments',
            'rows' => "Service | Time | Price\nBond repair treatment | 20 min | \$40\nScalp treatment | 30 min | \$45\nDeep conditioning | 20 min | \$30",
            'note' => 'Treatments can be added to any cut or colour.',
        ]);
        $this->place($p['services'], 'text', 12, ['text' => 'Prices depend on hair length and thickness, and on the stylist. Your stylist confirms the price before starting.', 'size' => 'small']);
        $this->place($p['services'], 'button', 12, ['label' => 'Book an appointment', 'url' => '/book', 'style' => 'primary', 'align' => 'left']);

        $p['about'] = $this->page('salon_page_about', 'About');
        $this->place($p['about'], 'heading', 12, ['text' => 'About Juniper Row', 'subtitle' => 'One chair above a bookshop, then two studios.', 'size' => 'large']);
        $this->place($p['about'], 'text', 12, ['text' => "Juniper Row opened with a single chair above a bookshop on Canal Street. Word got round, the chair became a studio, and a second studio followed up the hill.\n\nWe are still small on purpose. Your stylist has time to listen, to tell you what will really work for your hair, and to show you how to keep it looking good between visits."]);
        $this->place($p['about'], 'list', 12, ['title' => 'What we care about', 'columns' => '3', 'items' => [
            ['title' => 'Honest advice', 'text' => 'We tell you what suits your hair and your routine, not what costs most.'],
            ['title' => 'Less waste', 'text' => 'Colour is mixed by weight for each appointment, and foils are recycled.'],
            ['title' => 'Local art', 'text' => 'Our walls change every season, with work by artists from the neighbourhood.'],
        ]]);
        $this->place($p['about'], 'button', 12, ['label' => 'Book an appointment', 'url' => '/book', 'style' => 'primary', 'align' => 'left']);

        $p['team'] = $this->page('salon_page_team', 'Team');
        $this->place($p['team'], 'heading', 12, ['text' => 'Our team', 'subtitle' => 'Stylists and colourists across both studios.', 'size' => 'large']);
        $this->place($p['team'], 'list', 12, ['columns' => '3', 'items' => [
            ['title' => 'Ines', 'text' => 'Founder and senior stylist · Canal Street · precision bobs'],
            ['title' => 'Theo', 'text' => 'Colour director · Canal Street · blondes and balayage'],
            ['title' => 'Marisol', 'text' => 'Senior stylist · Hillside · curly and coily hair'],
            ['title' => 'Rowan', 'text' => 'Stylist · Hillside · short cuts and clipper work'],
            ['title' => 'Priya', 'text' => 'Colourist · Canal Street · bold and fashion colour'],
            ['title' => 'Calum', 'text' => 'Stylist · Canal Street · long layers'],
            ['title' => 'Juno', 'text' => 'Stylist · Hillside · event styling and updos'],
            ['title' => 'Dev', 'text' => 'Colourist · Hillside · grey blending'],
            ['title' => 'Ada', 'text' => 'Junior stylist · both studios · blow-dries and treatments'],
        ]]);
        $this->place($p['team'], 'text', 12, ['text' => 'Not sure who to see? Choose "No preference" when you book and we will match you with the right person.']);
        $this->place($p['team'], 'button', 12, ['label' => 'Book an appointment', 'url' => '/book', 'style' => 'primary', 'align' => 'left']);

        $p['locations'] = $this->page('salon_page_locations', 'Locations');
        $this->place($p['locations'], 'heading', 12, ['text' => 'Our studios', 'subtitle' => 'Two studios, ten minutes apart.', 'size' => 'large']);
        $this->place($p['locations'], 'list', 12, ['columns' => '2', 'items' => [
            ['title' => 'Canal Street', 'text' => '41 Canal Street, Harborview · +1 555 0141 · canal@salon.test'],
            ['title' => 'Hillside', 'text' => '9 Hillside Parade, Harborview · +1 555 0109 · hillside@salon.test'],
        ]]);
        $this->place($p['locations'], 'tabs', 12, ['title' => 'Opening hours', 'items' => [
            ['label' => 'Canal Street', 'text' => "Tuesday to Friday, 10:00 to 20:00.\n\nSaturday, 09:00 to 17:00. Closed Sunday and Monday."],
            ['label' => 'Hillside', 'text' => "Wednesday to Friday, 11:00 to 20:00.\n\nSaturday and Sunday, 10:00 to 17:00. Closed Monday and Tuesday."],
        ]]);
        $this->place($p['locations'], 'accordion', 12, ['title' => 'Getting here', 'first_open' => true, 'items' => [
            ['title' => 'Is there parking?', 'text' => 'Canal Street has metered parking out front. Hillside has free parking behind the parade.'],
            ['title' => 'Are the studios step-free?', 'text' => 'Hillside is step-free. Canal Street has two steps at the door; ring the bell and we bring a ramp.'],
            ['title' => 'Can I bring my child?', 'text' => 'Yes. Children are welcome, and we keep books and crayons at both studios.'],
        ]]);
        $this->place($p['locations'], 'button', 12, ['label' => 'Book an appointment', 'url' => '/book', 'style' => 'primary', 'align' => 'left']);

        $p['policies'] = $this->page('salon_page_policies', 'Policies');
        $this->place($p['policies'], 'heading', 12, ['text' => 'Salon policies', 'subtitle' => 'The small print, kept short.', 'size' => 'large']);
        $this->place($p['policies'], 'accordion', 12, ['first_open' => true, 'items' => [
            ['title' => 'Booking', 'text' => 'Send a booking request and we confirm a time by email, usually the same day.'],
            ['title' => 'Running late', 'text' => 'Call the studio. After 15 minutes we may need to shorten the service or move it.'],
            ['title' => 'Cancelling', 'text' => 'Please give us 24 hours. Late cancellations and missed appointments may be charged half the service price.'],
            ['title' => 'Patch tests', 'text' => 'New colour clients need a patch test at least 48 hours before their appointment.'],
            ['title' => 'Not happy?', 'text' => 'Tell us within a week and we will fix it free of charge.'],
            ['title' => 'Gift cards', 'text' => 'Gift cards are sold at both studios and can be used for any service. They last 12 months.'],
        ]]);

        $p['book'] = $this->page('salon_page_book', 'Book now');
        $this->place($p['book'], 'heading', 12, ['text' => 'Book an appointment', 'subtitle' => 'Ask for a time; we confirm by email.', 'size' => 'large']);
        $this->place($p['book'], 'text', 12, ['text' => 'Pick a service, a studio and a day that suits you. Prices are on the services page, and the policies cover cancelling.']);
        $this->place($p['book'], 'webform', 12, [
            'meta_id' => $booking->id,
            'title' => 'Booking request',
            'subtitle' => 'We reply by email, usually the same day.',
            'submit_label' => 'Send booking request',
            'done_text' => 'Thank you. We will email you to confirm the time.',
        ]);

        return $p;
    }

    /** Replaces a meta's params. Each row: [field_path, label, data_type, extra attributes]. */
    private function params(Meta $meta, array $rows): void
    {
        MetaParam::where('main_meta_id', $meta->id)->delete();
        foreach ($rows as $i => [$field, $label, $type, $extra]) {
            MetaParam::create(['main_meta_id' => $meta->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field, 'label_name' => $label, 'data_type' => $type] + $extra);
        }
    }

    private function page(string $code, string $label): Meta
    {
        $page = Meta::updateOrCreate(['code' => $code], [
            'name' => "{$label} · Juniper Row Salon website",
            'label_name' => $label,
            'type_id' => $this->types['page'],
            'description' => 'A page of the Juniper Row Salon demo website.',
            'is_active' => true,
        ]);
        MetaParam::where('main_meta_id', $page->id)->delete();
        Meta::where('ref_meta_id', $page->id)->where('type_id', $this->types['widget'])->delete();

        return $page;
    }

    private function place(Meta $page, string $widgetCode, int $w, array $config): void
    {
        $widget = Widget::where('code', $widgetCode)->firstOrFail();
        $code = "{$page->code}_{$widgetCode}_".++$this->order;
        $meta = Meta::create([
            'code' => $code,
            'name' => "{$widget->name} on {$page->label_name}",
            'type_id' => $this->types['widget'],
            'widget_id' => $widget->id,
            'ref_meta_id' => $page->id,
            'json_config' => array_merge($widget->defaults(), $config),
            'is_active' => true,
        ]);
        MetaParam::create([
            'main_meta_id' => $page->id,
            'order_number' => $this->order,
            'field_path' => $code,
            'param_name' => $code,
            'data_type' => 'widget',
            'ref_meta_id' => $meta->id,
            'is_show' => true,
            'json_config' => ['w' => $w],
        ]);
    }

    /**
     * Publishes every page without a release, linked pages before the pages linking to them.
     * Any floor or reflex finding stops the migration.
     */
    private function publish(Meta $site): void
    {
        $admin = $this->admin();
        if (! $admin) {
            return;
        }
        $rank = ['policies' => 1, 'book' => 2, 'services' => 3, 'team' => 4, 'locations' => 4, 'about' => 5, 'home' => 6];
        $entries = Sites::entries($site)->sortBy(fn (MetaParam $e) => $rank[$this->slugOf($e)] ?? 0)->values();
        foreach ($entries as $entry) {
            if (SiteRelease::where('param_id', $entry->id)->exists()) {
                continue;
            }
            $issues = SiteChecks::page($site, $entry, Sites::snapshot($entry, $admin));
            $blocking = array_filter($issues, fn ($i) => $i['level'] !== 'finish');
            if ($blocking !== []) {
                throw new RuntimeException("Page {$entry->field_path} fails the site checks: ".json_encode(array_values($blocking)));
            }
            Sites::publish($site, $entry, $admin, null, null);
        }
    }

    private function slugOf(MetaParam $entry): string
    {
        $slug = $entry->json_config['slug'] ?? $entry->field_path;

        return $slug === '' ? 'home' : (string) $slug;
    }

    /** The first administrator: roles live in this customer's schema, users in the main one. */
    private function admin(): ?User
    {
        $ids = DB::table('user_roles')->whereIn('role_id', Role::where('code', Role::ADMIN)->select('id'))->pluck('user_id');

        return User::whereIn('id', $ids)->orderBy('id')->first();
    }
};
