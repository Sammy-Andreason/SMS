<?php

declare(strict_types=1);

namespace App\Modules\Website\StartingContent;

/**
 * The school's starting content (website plan W12, design "Starting content"): the frozen demo's text (repo-root
 * website-demo/, frozen in W1), as plain arrays the module's own Actions take, so the live site starts as the demo
 * and staff then edit it. LoadStartingContent loads it.
 *
 * The demo's public text is the school's own and is kept as written, except (plan N10, Global Constraints):
 *  - every em dash is rewritten: a colon after a bold label (the view prints the label, then ": "), otherwise a comma,
 *    a colon or a new sentence; en dashes in ranges and in "Parent–facilitator" stay;
 *  - the four places the demo says the banned word are reworded, verbatim from the plan;
 *  - placeholder names ("Name Surname") become a person with no name (kept, hidden from the public until staff fill
 *    it in); the demo's notes ("Demo note", the "(Demo mode" lines, its REPLACE and CONFIRM comments) are left out;
 *  - the page titles read "Nazhoen Pelri School: ...".
 *
 * Photos are named by their path under the starting photos' root (config `sites.starting_photos`, N28), never read
 * here: no photo bytes live under app/. A path the root does not hold (the fine-arts card, N12; the people's
 * headshots the demo lacks) leaves its box empty when loaded.
 */
final class StartingContent
{
    /**
     * Each page's text, by PageKey value, in the shape SavePageDraft takes (Pages\PageSchema): a photo box as
     * `{id: null, alt, upload}` with `upload` the photo's path under the root (LoadStartingContent swaps it for the
     * file), a safe box as its source text, the admissions lists at `documents.items` and `faq.items` (WR56).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function pages(): array
    {
        return [
            'home' => [
                'hero' => [
                    'photo' => self::photo('img/hero/hero-1.jpg'),
                    'eyebrow' => 'ན་གཞོན་དཔལ་རི་སློབ་གྲ། · Thimphu, Bhutan',
                    'headline' => "Locally rooted.\nGlobally competent.",
                    'subline' => 'Place-based education that connects Bhutanese values with modern learning, where the classroom extends into our own valley.',
                    'primary' => ['label' => 'Enrol your child', 'target' => 'enquiry'],
                    'secondary' => ['label' => 'Explore academics', 'target' => 'academics'],
                ],
                'stats' => [
                    ['value' => '150+', 'label' => 'Students'],
                    ['value' => '30+', 'label' => 'Facilitators'],
                    ['value' => '7', 'label' => 'Grades'],
                    ['value' => '10+', 'label' => 'Academy programs'],
                ],
                'quotes' => [
                    [
                        'text' => '"The youth comprise more than half of our total population. Therefore, the way we handle the development of children and youth will have a crucial bearing on every development goal that this nation has set collectively."',
                        'name' => 'Her Majesty Gyalyum Ashi Tseyring Pem Wangchuck',
                        'title' => 'Founder',
                        'portrait' => self::photo('img/people/founder.jpg', 'Portrait of Her Majesty Gyalyum Ashi Tseyring Pem Wangchuck'),
                    ],
                    [
                        'text' => '"Education is the key to unlocking endless possibilities. As educators, we have the power to ignite curiosity and foster growth in every child."',
                        'name' => 'Tshewang Choden Wangdi',
                        'title' => 'Principal',
                        'portrait' => self::photo('img/people/principal.jpg', 'Portrait of Tshewang Choden Wangdi'),
                    ],
                ],
                'why' => [
                    'photo' => self::photo('img/why/hands-on-1.jpg', 'Hands-on learning'),
                    'eyebrow' => 'Why NPS',
                    'heading' => 'Learning that starts in our own valley',
                    'text' => 'Place-Based Education connects learning with local communities. Lessons begin with the culture, ecology and economy students already know, then reach outward to the world.',
                    'points' => [
                        ['label' => 'Real-world projects', 'text' => 'learning happens inside and outside the classroom, on themes students can touch.'],
                        ['label' => 'Community partnerships', 'text' => 'local organisations and businesses are part of the curriculum.'],
                        ['label' => 'Learner agency', 'text' => 'facilitators guide the learning, so children feel in control of their education.'],
                    ],
                ],
                'academies' => [
                    'heading' => 'The Academies',
                    'line' => 'After-school programs led by experienced professionals: a standout in Bhutan.',
                    'cards' => [
                        ['photo' => self::photo('img/academies/sports.jpg'), 'title' => 'Sports', 'line' => 'Exceptional coaching, team spirit, and play.'],
                        ['photo' => self::photo('img/academies/performing-arts.jpg'), 'title' => 'Performing Arts', 'line' => 'Music, dance and drama on a real stage.'],
                        ['photo' => self::photo('img/academies/fine-arts.jpg'), 'title' => 'Fine Arts & Crafts', 'line' => 'Traditional and contemporary making, hands first.'],
                    ],
                ],
                'cta' => ['line' => 'Ready to give your child a locally rooted education?', 'button' => 'Start admission'],
                'seo' => [
                    'title' => 'Nazhoen Pelri School: Locally rooted. Globally competent.',
                    'description' => 'Nazhoen Pelri School, Thimphu: place-based education combining Bhutanese values with modern learning.',
                ],
            ],
            'about' => [
                'head' => ['eyebrow' => 'About', 'title' => 'A school built around the child', 'sub' => 'Established 2023 under the Youth Development Fund, Thimphu.'],
                'story' => [
                    'photo' => self::photo('img/campus/campus-1.jpg', 'The school campus'),
                    'eyebrow' => 'Our story & ethos',
                    'heading' => 'Traditional values, modern learning',
                    'text' => "Nazhoen Pelri School is a symbol of education and cultural heritage. We combine traditional Bhutanese values with modern learning, promoting a holistic education that prepares students to be global citizens.\n\n"
                        ."Our ethos centres on nurturing children's happiness and wellbeing through a dynamic learning environment: a safe and caring place where every child feels secure, valued, and motivated to reach their full potential.",
                ],
                'welcome' => [
                    'photo' => self::photo('img/people/principal.jpg', 'Tshewang Choden Wangdi, Principal'),
                    'quote' => '"Every child arrives curious. Our job is to keep it that way."',
                    'message' => 'Welcome to Nazhoen Pelri School. Here, learning begins with the world our children already know, their families, their valley, their culture, and grows outward with confidence. I warmly invite you to visit us and see place-based education in action.',
                    'name' => 'Tshewang Choden Wangdi',
                    'title' => 'Principal',
                ],
                'people' => [
                    'heading' => 'Our people',
                    'line' => 'The board, management, and facilitators who treat the school as a shared project with the child.',
                ],
                'cta' => ['line' => 'Come and see the school for yourself', 'button' => 'Arrange a visit'],
                'seo' => [
                    'title' => 'Nazhoen Pelri School: About',
                    'description' => 'The story, ethos, and people of Nazhoen Pelri School, a YDF school in Thimphu nurturing happy, confident learners.',
                ],
            ],
            'academics' => [
                'head' => ['eyebrow' => 'Academics', 'title' => 'How children learn at NPS', 'sub' => 'A country-leading curriculum, delivered through Place-Based Education.'],
                'pbe' => [
                    'heading' => 'Place-Based Education',
                    'line' => 'Every project follows the same simple arc: rooted here, reaching outward.',
                    'steps' => [
                        ['title' => 'Start local', 'text' => 'A theme from our own community: a river, a craft, a festival, a market.'],
                        ['title' => 'Investigate', 'text' => 'Observation, inquiry and data collection, inside and outside the classroom.'],
                        ['title' => 'Partner up', 'text' => 'Community organisations and businesses join as real-world guides.'],
                        ['title' => 'Go global', 'text' => 'Connect local findings to regional and global issues, and present them.'],
                    ],
                ],
                'curriculum' => [
                    'heading' => 'The curriculum',
                    'line' => 'Fourteen subjects and facilities, organised around five clusters.',
                    'clusters' => [
                        ['title' => 'Languages', 'subjects' => 'English · Dzongkha', 'accent' => false],
                        ['title' => 'STEM', 'subjects' => 'Mathematics · Science · ICT · STEAM room', 'accent' => false],
                        ['title' => 'Arts & Culture', 'subjects' => 'Music · Drama · Art · Choeshay Leyrim', 'accent' => false],
                        ['title' => 'Body & Wellbeing', 'subjects' => 'Physical Education · Gymnastics', 'accent' => false],
                        ['title' => 'Signature', 'subjects' => 'Place-Based Learning · Social Studies · expert facilitators from around the world', 'accent' => true],
                    ],
                ],
                'academies' => [
                    'heading' => 'The Academies',
                    'line' => 'A dynamic after-school program overseen by Artistic Director James Senge Gattuso. Each academy is led by experienced professionals and aims to provide exceptional training: a standout program in Bhutan.',
                    'cards' => [
                        ['photo' => self::photo('img/academies/sports.jpg'), 'title' => 'Sports', 'text' => 'Athletics, games and team sport with professional coaching: confidence through movement.'],
                        ['photo' => self::photo('img/academies/performing-arts.jpg'), 'title' => 'Performing Arts', 'text' => 'Music, dance and drama: traditional Bhutanese performance alongside contemporary stagecraft.'],
                        ['photo' => self::photo('img/academies/fine-arts.jpg'), 'title' => 'Fine Arts & Crafts', 'text' => 'Drawing, painting and craftsmanship: hands-first making in the Bhutanese tradition.'],
                    ],
                ],
                'cta' => ['line' => 'See a school day in pictures', 'button' => 'Visit the gallery'],
                'seo' => [
                    'title' => 'Nazhoen Pelri School: Academics',
                    'description' => 'Place-Based Education, a 14-subject curriculum, and the after-school Academies at Nazhoen Pelri School.',
                ],
            ],
            'admissions' => [
                'head' => ['eyebrow' => 'Admissions', 'title' => 'Joining Nazhoen Pelri School', 'sub' => 'Four simple steps from first hello to first day of school.'],
                'steps' => [
                    ['title' => 'Enquire', 'text' => 'Send the inquiry form below. We respond within two working days.'],
                    ['title' => 'Visit', 'text' => 'Tour the campus with your child and meet our facilitators.'],
                    ['title' => 'Apply', 'text' => 'Complete the application form and submit the required documents.'],
                    ['title' => 'Enrol', 'text' => 'Receive your offer, confirm the place, and join the NPS family.'],
                ],
                'documents' => [
                    'heading' => "What you'll need",
                    'items' => [
                        ['label' => 'Birth certificate', 'text' => 'or CID copy of the child.'],
                        ['label' => 'Two passport photos', 'text' => 'of the child.'],
                        ['label' => 'Parent/guardian CID', 'text' => 'copies.'],
                        ['label' => 'Previous school records', 'text' => 'if transferring.'],
                        ['label' => 'Immunisation record', 'text' => 'from your health centre.'],
                    ],
                ],
                'faq' => [
                    'heading' => 'Frequently asked',
                    'items' => [
                        ['question' => 'Which grades does NPS offer?', 'answer' => "Six grade levels across the primary years. Contact the office to confirm availability in your child's grade for the coming intake."],
                        ['question' => 'What are the school fees?', 'answer' => 'Fee structure is shared during your visit or on request from the school office.'],
                        ['question' => 'What are the school hours?', 'answer' => 'Regular classes run on weekday mornings and afternoons; Academy programs follow after school.'],
                        ['question' => 'Are the Academies included?', 'answer' => 'The after-school Academies (Sports, Performing Arts, Fine Arts & Crafts) are part of NPS life. The office can advise on schedules and any additional costs.'],
                        ['question' => 'Is there a behaviour policy?', 'answer' => 'Yes. Our behaviour policy is available from the school office and centres on wellbeing, respect, and restorative practice.'],
                    ],
                ],
                'enquiry' => ['heading' => 'Admission inquiry', 'line' => 'Tell us a little about your child. Someone will be in touch.'],
                'seo' => [
                    'title' => 'Nazhoen Pelri School: Admissions',
                    'description' => 'How to enrol at Nazhoen Pelri School: admission steps, requirements, FAQ, and an inquiry form.',
                ],
            ],
            'events' => [
                'head' => ['eyebrow' => 'Events', 'title' => 'School calendar', 'sub' => 'Celebrations, school days, holidays and parent meetings. For announcements and vacancies, see News & Updates.'],
                'past' => ['heading' => 'Past events', 'line' => 'Moments from recent school events: tap a photo to view it large.'],
                'seo' => [
                    'title' => 'Nazhoen Pelri School: Events',
                    'description' => 'Events calendar for Nazhoen Pelri School: school days, celebrations, holidays and parent meetings.',
                ],
            ],
            'news' => [
                'head' => ['eyebrow' => 'News & Updates', 'title' => "What's new at NPS", 'sub' => 'School news, notices, circulars and job vacancies, all in one place. Looking for dates? See the events calendar.'],
                'seo' => [
                    'title' => 'Nazhoen Pelri School: News & Updates',
                    'description' => 'School news, notices, circulars, and job vacancies at Nazhoen Pelri School.',
                ],
            ],
            'gallery' => [
                'head' => ['eyebrow' => 'Gallery', 'title' => 'Life at NPS', 'sub' => 'Three albums: click any photo to view it large.'],
                'seo' => [
                    'title' => 'Nazhoen Pelri School: Gallery',
                    'description' => 'Photos of life at Nazhoen Pelri School: the Academies, field trips, and campus.',
                ],
            ],
            'contact' => [
                'head' => ['eyebrow' => 'Contact', 'title' => 'Come and find us', 'sub' => "YDF Campus, Thimphu. We'd love to show you around."],
                'heading' => 'Get in touch',
                'place' => 'Youth Development Fund, Thimphu, Bhutan',
                'address' => 'YDF Campus, Thimphu, Bhutan',
                'message' => ['heading' => 'Quick message'],
                'seo' => [
                    'title' => 'Nazhoen Pelri School: Contact',
                    'description' => 'Find Nazhoen Pelri School on the map: email, Facebook, and a quick message form.',
                ],
            ],
            'site' => [
                'logo' => self::photo('logo.jpg', 'Nazhoen Pelri School logo'),
                'name' => ['line1' => 'Nazhoen Pelri', 'line2' => 'School'],
                'email' => 'admin@nazhoenpelri.com',
                'phone' => '',
                'facebook' => 'https://www.facebook.com/nazhoenpelrischool',
                'footer' => [
                    'line' => 'Locally rooted. Globally competent.',
                    'address' => 'YDF Campus, Thimphu, Bhutan',
                    'copyright' => '© 2026 Nazhoen Pelri School · Youth Development Fund',
                ],
                'seo' => [
                    'title' => 'Nazhoen Pelri School: Locally rooted. Globally competent.',
                    'description' => 'Nazhoen Pelri School, Thimphu: place-based education combining Bhutanese values with modern learning.',
                ],
            ],
        ];
    }

    /**
     * The demo's eight News & Updates posts, in SavePost's shape (its `cover` the photo's path under the root): the
     * sample article's text as the "Sports Academy wins inter-school meet" body, its gallery link root-relative; the
     * others with their title and a one-line summary.
     *
     * @return list<array{kind: string, title: string, shown_on: string, summary: string, body: string, job_type: ?string, apply_by: ?string, cover: ?string, cover_alt: ?string}>
     */
    public static function posts(): array
    {
        $post = fn (string $kind, string $title, string $shownOn, string $summary, string $body = '', ?string $jobType = null, ?string $applyBy = null, ?string $cover = null, ?string $coverAlt = null): array => [
            'kind' => $kind, 'title' => $title, 'shown_on' => $shownOn, 'summary' => $summary, 'body' => $body,
            'job_type' => $jobType, 'apply_by' => $applyBy, 'cover' => $cover, 'cover_alt' => $coverAlt,
        ];

        return [
            $post('vacancy', 'Hiring: Mathematics facilitator', '2026-11-10', 'We are looking for a full-time Mathematics facilitator.', jobType: 'Full-time', applyBy: '2026-11-30'),
            $post('news', 'STEAM room opens for project season', '2026-11-05', 'The STEAM room is open for this season of project work.'),
            $post('notice', 'Annual examination timetable published', '2026-11-02', 'The timetable for the annual examinations is now published.'),
            $post('vacancy', 'Hiring: Administrative & accounts assistant', '2026-10-28', 'We are looking for a full-time administrative and accounts assistant.', jobType: 'Full-time', applyBy: '2026-11-20'),
            $post('circular', 'Revised school bus routes from November', '2026-10-21', 'The school bus routes change from November.'),
            $post('news', 'New library wing opens to all grades', '2026-10-14', 'The new library wing is open to every grade.'),
            $post('notice', 'Admissions open for the 2027 intake', '2026-10-07', 'Admissions are open for the 2027 intake.'),
            $post(
                'news',
                'Sports Academy wins inter-school meet',
                '2026-05-28',
                'Our Sports Academy returned from the Thimphu inter-school athletics meet with the overall team trophy.',
                "Our Sports Academy returned from the Thimphu inter-school athletics meet with the overall team trophy, the school's first since the Academies launched.\n\n"
                    ."Twenty-two students represented NPS across track and field events. Beyond the medals, coaches highlighted the sportsmanship shown by every participant: warming up alongside competitors, cheering every finish, and carrying themselves with the respect we practise daily at school.\n\n"
                    .'"The trophy is wonderful, but what made me proudest was how our children behaved when nobody was watching," said Artistic Director James Senge Gattuso, who oversees the Academies program.'."\n\n"
                    .'The team will be celebrated at the next morning assembly. Photographs from the meet are in the [gallery](/gallery).',
                cover: 'img/academies/sports.jpg',
                coverAlt: 'The Sports Academy',
            ),
        ];
    }

    /**
     * The demo's events, all published, in SaveEvent's shape plus the write-up (safe text source) and the photos'
     * paths under the root (the first is the cover): its upcoming list as it stands (the dates as the demo has them),
     * then its past events with their write-ups and photos. The line under an upcoming event's title is its place.
     *
     * @return list<array{title: string, starts_on: string, ends_on: ?string, starts_at: ?string, place: ?string, type: string, note: ?string, write_up: string, photos: list<string>}>
     */
    public static function events(): array
    {
        $event = self::event(...);
        $photos = fn (string $folder, int $count): array => self::numbered('img/events/'.$folder, $count);

        return [
            $event('Annual Sports Day', '2026-11-20', 'school', 'School grounds', '09:00'),
            $event('Place-Based Learning Showcase', '2026-11-27', 'parents', 'Parents & community', '10:00'),
            $event('Annual examinations begin', '2026-12-01', 'academic', 'All grades'),
            $event('Parent–facilitator conferences', '2026-12-12', 'parents', 'By appointment'),
            $event('National Day', '2026-12-17', 'holiday', 'School closed'),
            $event('Prize-giving & closing ceremony', '2026-12-18', 'school', 'All families welcome'),
            $event('Winter break begins', '2026-12-19', 'holiday', 'Whole school'),
            $event('Orientation for new families', '2027-02-15', 'parents', '2027 intake', '10:00'),
            $event('2027 academic year begins', '2027-02-22', 'academic', 'Whole school'),
            $event('Science fair', '2026-10-23', 'academic', null, writeUp: 'Students demonstrated their own experiments and projects to families, facilitators and visitors.', photos: $photos('science-fair-2026', 4)),
            $event('Field study week', '2026-09-18', 'academic', null, writeUp: 'Learning outdoors: gardening on campus, forest walks and exploring the streams of our valley.', photos: $photos('field-study-week-2026', 4)),
            $event('Menstrual Hygiene Day', '2026-05-28', 'school', null, writeUp: 'Staff marked the day with an awareness drive and distribution of hygiene supplies.', photos: $photos('menstrual-hygiene-day-2026', 1)),
            $event('Annual Sports Day 2025', '2025-11-21', 'school', null, writeUp: "Basketball, team games, a gymnastics display and the much-loved parents' race.", photos: $photos('sports-day-2025', 4)),
        ];
    }

    /**
     * The gallery's three albums, in the demo's order, each with its photos' paths under the root.
     *
     * @return list<array{name: string, photos: list<string>}>
     */
    public static function albums(): array
    {
        $photos = fn (string $folder, int $count): array => self::numbered('img/gallery/'.$folder, $count);

        return [
            ['name' => 'Academies & clubs', 'photos' => $photos('academies', 6)],
            ['name' => 'Outdoor learning', 'photos' => $photos('field-trips', 4)],
            ['name' => 'Campus life', 'photos' => $photos('campus', 8)],
        ];
    }

    /**
     * Our People: the demo's three groups and their rows in order. A placeholder name is null (the row is kept and
     * hidden from the public until staff fill it in); the principal and the Academies' director keep their names.
     * Each photo is the demo's path (most are not in the demo's folder yet, so they load empty).
     *
     * @return list<array{group: string, rows: list<array{name: ?string, role: string, photo: ?string}>}>
     */
    public static function people(): array
    {
        $row = fn (?string $name, string $role, string $photo): array => ['name' => $name, 'role' => $role, 'photo' => 'img/people/'.$photo.'.jpg'];

        return [
            ['group' => 'Board members', 'rows' => [
                $row(null, 'Chairperson', 'board-1'),
                $row(null, 'Board Member', 'board-2'),
                $row(null, 'Board Member', 'board-3'),
                $row(null, 'Board Member', 'board-4'),
            ]],
            ['group' => 'Management team', 'rows' => [
                $row('Tshewang Choden Wangdi', 'Principal', 'principal'),
                $row('James Senge Gattuso', 'Artistic Director, The Academies', 'staff-1'),
                $row(null, 'Head of Early Years', 'staff-2'),
                $row(null, 'Head of Place-Based Learning', 'staff-3'),
            ]],
            ['group' => 'Facilitators', 'rows' => [
                $row(null, 'Early Years Facilitator', 'facilitator-1'),
                $row(null, 'Primary Facilitator', 'facilitator-2'),
                $row(null, 'Arts Facilitator', 'facilitator-3'),
                $row(null, 'Music & Movement Facilitator', 'facilitator-4'),
            ]],
        ];
    }

    /**
     * One event, published when loaded, in the shape events() gives.
     *
     * @param  list<string>  $photos
     * @return array{title: string, starts_on: string, ends_on: ?string, starts_at: ?string, place: ?string, type: string, note: ?string, write_up: string, photos: list<string>}
     */
    private static function event(string $title, string $startsOn, string $type, ?string $place, ?string $startsAt = null, string $writeUp = '', array $photos = []): array
    {
        return [
            'title' => $title, 'starts_on' => $startsOn, 'ends_on' => null, 'starts_at' => $startsAt, 'place' => $place,
            'type' => $type, 'note' => null, 'write_up' => $writeUp, 'photos' => $photos,
        ];
    }

    /** @return list<string> `{$folder}/01.jpg` to the $count-th, as the demo numbers an album's photos */
    private static function numbered(string $folder, int $count): array
    {
        return array_map(fn (int $n): string => sprintf('%s/%02d.jpg', $folder, $n), range(1, $count));
    }

    /** @return array{id: null, alt: string, upload: string} a photo box loaded from $path under the root */
    private static function photo(string $path, string $alt = ''): array
    {
        return ['id' => null, 'alt' => $alt, 'upload' => $path];
    }
}
