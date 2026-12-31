<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ImportYoutubeLessonVideo;
use App\Models\ActivityLog;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\CoursePackage;
use App\Models\Enrollment;
use App\Models\Instructor;
use App\Models\Lesson;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CourseController extends Controller
{
    public function index(Request $request): Response
    {
        $isContentManager = $request->user()->hasRole('content_manager');
        $perPage = (int) ($request->per_page ?? 15);

        // 'order' is the default (matches the drag-order the public site
        // uses) -- 'title'/'date' are the two sortable columns the admin
        // list header offers, each toggling asc/desc on repeat clicks.
        $sort = in_array($request->sort, ['title', 'date'], true) ? $request->sort : 'order';
        $direction = $request->direction === 'desc' ? 'desc' : 'asc';
        $sortColumn = $sort === 'title' ? 'title' : ($sort === 'date' ? 'created_at' : 'order');

        $courses = Course::with(['category', 'instructor'])
            ->withCount([
                'enrollments as enrollments_count' => fn ($q) => $q->where('status', 'active'),
                'sections', 'lessons', 'quizzes', 'assignments',
            ])
            // Cheapest currently-active package price, so the list can show
            // a real "from Rs X" figure without loading every package --
            // falls back to the course's own base_price (see courses
            // migration) when it has no packages at all.
            ->withMin(['packages as cheapest_package_price' => fn ($q) => $q->where('is_active', true)], 'price')
            // A content manager only ever sees the courses they're
            // assigned to -- everyone else (owner/staff) sees all of them.
            ->when($isContentManager, fn ($q) => $q->whereIn('id', $request->user()->managedCourses()->pluck('courses.id')))
            ->when($request->search, fn ($q, $s) => $q->where('title', 'like', "%{$s}%"))
            ->when($request->status === 'active', fn ($q) => $q->where('status', 'published'))
            ->when($request->status === 'inactive', fn ($q) => $q->whereIn('status', ['draft', 'hidden']))
            ->when($request->category_id, fn ($q, $id) => $q->where('category_id', $id))
            ->orderBy($sortColumn, $direction)
            ->paginate($perPage)
            ->withQueryString();

        $baseline = Course::query()->when($isContentManager, fn ($q) => $q->whereIn('id', $request->user()->managedCourses()->pluck('courses.id')));

        return Inertia::render('Admin/Courses/Index', [
            'courses' => $courses,
            'categories' => CourseCategory::orderBy('order')->get(['id', 'name']),
            'filters' => $request->only(['search', 'status', 'per_page', 'category_id']) + ['sort' => $sort, 'direction' => $direction],
            'stats' => [
                'total' => (clone $baseline)->count(),
                'active' => (clone $baseline)->where('status', 'published')->count(),
                'enrolled' => (clone $baseline)->withCount(['enrollments as active_enrollments_count' => fn ($q) => $q->where('status', 'active')])->get()->sum('active_enrollments_count'),
            ],
        ]);
    }

    // The course list's own status dropdown -- sets any of the three real
    // states directly, unlike the old two-way toggle it replaces (which
    // could only flip published <-> hidden and had no way to pick "draft"
    // from the list at all).
    public function updateStatus(Request $request, Course $course)
    {
        abort_unless($request->user()->canManageCourse($course), 403);

        $data = $request->validate(['status' => 'required|in:draft,published,hidden']);
        $course->update($data);
        ActivityLog::record('edited', 'Course', $course->id, 'Course "'.$course->title.'" status set to '.$data['status'].'.', $course->id);

        return back()->with('success', 'Status updated.');
    }

    // The course list's bulk-action bar (select rows, pick an action,
    // Apply) -- same per-course rules as the single-course endpoints
    // (content managers can't delete, a course with an active enrollment
    // can't be deleted), just applied to a whole selection in one request
    // instead of firing one network call per row.
    public function bulkAction(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:courses,id',
            'action' => 'required|in:publish,draft,hidden,delete',
        ]);

        $isContentManager = $request->user()->hasRole('content_manager');
        abort_if($isContentManager && $data['action'] === 'delete', 403);

        $courses = Course::whereIn('id', $data['ids'])
            ->when($isContentManager, fn ($q) => $q->whereIn('id', $request->user()->managedCourses()->pluck('courses.id')))
            ->get();

        if ($data['action'] === 'delete') {
            $skipped = 0;
            foreach ($courses as $course) {
                if ($course->enrollments()->where('status', 'active')->exists()) {
                    $skipped++;

                    continue;
                }
                $course->delete();
            }
            $message = $skipped > 0
                ? 'Removed '.($courses->count() - $skipped)." course(s). {$skipped} skipped -- still has active students enrolled."
                : 'Removed '.$courses->count().' course(s).';

            return back()->with($skipped > 0 ? 'error' : 'success', $message);
        }

        $status = $data['action'] === 'publish' ? 'published' : $data['action'];
        $courses->each->update(['status' => $status]);

        return back()->with('success', 'Updated '.$courses->count().' course(s).');
    }

    // Swaps this course's `order` with whichever course sits immediately
    // before/after it (site-wide, by order then id as a tiebreak -- every
    // course defaults to order=0, so id is what makes the ordering
    // well-defined until an admin actually starts reordering). Lets an
    // admin curate the order courses appear in on the public Courses page
    // and homepage, which previously had no control at all.
    public function move(Request $request, Course $course)
    {
        abort_unless($request->user()->canManageCourse($course), 403);

        $direction = $request->validate(['direction' => 'required|in:up,down'])['direction'];

        // Scoped to courses this user can see at all (same as index()) --
        // otherwise a content manager could nudge the order of a course
        // outside their assigned set just by being adjacent to it.
        $isContentManager = $request->user()->hasRole('content_manager');
        $neighborQuery = Course::query()->when($isContentManager, fn ($q) => $q->whereIn('id', $request->user()->managedCourses()->pluck('courses.id')));

        // Grouped in a single where(closure) so this ANDs with the
        // content-manager scope above instead of orWhere-ing past it.
        $neighbor = $direction === 'up'
            ? (clone $neighborQuery)
                ->where(fn ($q) => $q->where('order', '<', $course->order)
                    ->orWhere(fn ($q2) => $q2->where('order', $course->order)->where('id', '<', $course->id)))
                ->orderByDesc('order')->orderByDesc('id')->first()
            : (clone $neighborQuery)
                ->where(fn ($q) => $q->where('order', '>', $course->order)
                    ->orWhere(fn ($q2) => $q2->where('order', $course->order)->where('id', '>', $course->id)))
                ->orderBy('order')->orderBy('id')->first();

        if ($neighbor) {
            [$course->order, $neighbor->order] = [$neighbor->order, $course->order];
            $course->save();
            $neighbor->save();
        }

        return back();
    }

    public function create(Request $request): Response
    {
        // Creating (and, below, deleting) a whole course -- including its
        // pricing structure -- stays owner/staff-only; a content manager
        // works within courses already assigned to them.
        abort_if($request->user()->hasRole('content_manager'), 403);

        return Inertia::render('Admin/Courses/Form', [
            'categories' => CourseCategory::orderBy('name')->get(['id', 'name']),
            'instructors' => Instructor::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        abort_if($request->user()->hasRole('content_manager'), 403);

        $data = $this->validateCourse($request);
        $data['slug'] = $this->uniqueSlug($data['title']);
        $data['short_description'] = $this->deriveShortDescription($data['description'] ?? null);
        $tags = $data['tags'] ?? '';
        unset($data['tags'], $data['thumbnail']);
        $data['thumbnail_path'] = $request->hasFile('thumbnail') ? $request->file('thumbnail')->store('courses', 'public') : null;

        // Client: remove the per-course Quizzes/Flashcards/Tests/Assignments
        // checkboxes from the form -- what actually gates student access is
        // the module-purchase system now (Enrollment::grantsModule()), so
        // these just stay on for every course, same as Lectures/Notes
        // already always were. Forced true here rather than left to the
        // column's own false default -- that exact default silently broke
        // Custom Quiz on several courses before (see the form's old
        // comment), so a new course defaulting to "nothing enabled" is a
        // known trap, not a safe thing to reintroduce.
        $data += ['quizzes_enabled' => true, 'flashcards_enabled' => true, 'tests_enabled' => true, 'assignments_enabled' => true];

        $course = Course::create($data);
        $this->syncTags($course, $tags);
        ActivityLog::record('added', 'Course', $course->id, "Course \"{$course->title}\" was created.", $course->id);

        return redirect()->route('admin.courses.edit', $course)->with('success', 'Course created. Add lessons and packages below.');
    }

    public function edit(Request $request, Course $course): Response
    {
        abort_unless($request->user()->canManageCourse($course), 403);

        $course->load([
            'packages',
            'lessons' => fn ($q) => $q->orderBy('order'),
            'sections' => fn ($q) => $q->orderBy('order')->with(['lessons' => fn ($q2) => $q2->orderBy('order')]),
            'tags',
        ]);

        return Inertia::render('Admin/Courses/Form', [
            'course' => $course,
            'categories' => CourseCategory::orderBy('name')->get(['id', 'name']),
            'instructors' => Instructor::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, Course $course)
    {
        abort_unless($request->user()->canManageCourse($course), 403);

        $data = $this->validateCourse($request);
        $data['short_description'] = $this->deriveShortDescription($data['description'] ?? null);
        $tags = $data['tags'] ?? '';
        unset($data['tags'], $data['thumbnail']);

        if ($request->hasFile('thumbnail')) {
            if ($course->thumbnail_path) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($course->thumbnail_path);
            }
            $data['thumbnail_path'] = $request->file('thumbnail')->store('courses', 'public');
        }

        $course->update($data);
        $this->syncTags($course, $tags);
        ActivityLog::record('edited', 'Course', $course->id, "Course \"{$course->title}\" was updated.", $course->id);

        return back()->with('success', 'Course updated.');
    }

    // Uploading a new thumbnail already replaces the old one (see update()
    // above) -- this is the other half, removing one with nothing to
    // replace it, same pattern as WebsiteController::destroyLogo().
    public function destroyThumbnail(Request $request, Course $course)
    {
        abort_unless($request->user()->canManageCourse($course), 403);

        if ($course->thumbnail_path) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($course->thumbnail_path);
            $course->update(['thumbnail_path' => null]);
        }

        return back()->with('success', 'Thumbnail removed.');
    }

    // Free-text, comma-separated tags -- find-or-create by name so admins
    // can type "Army, Navy, PAF" without ever managing a separate tags
    // screen. Kept deliberately lightweight since tags are a search/filter
    // aid, not a structural feature like Topics.
    private function syncTags(Course $course, string $raw): void
    {
        $names = collect(explode(',', $raw))
            ->map(fn ($n) => trim($n))
            ->filter()
            ->unique();

        $ids = $names->map(function ($name) {
            return \App\Models\Tag::firstOrCreate(
                ['name' => $name],
                ['slug' => Str::slug($name)],
            )->id;
        });

        $course->tags()->sync($ids);
    }

    public function destroy(Request $request, Course $course)
    {
        abort_if($request->user()->hasRole('content_manager'), 403);

        // Enrollments (and their payments) cascade-delete with the course
        // -- fine for a course nobody ever bought into, but silently
        // wiping paying students' history is a different kind of mistake
        // than deleting an empty course, so block it instead of just
        // warning in the confirm() dialog.
        $activeCount = $course->enrollments()->where('status', 'active')->count();
        if ($activeCount > 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'course' => "Can't delete \"{$course->title}\": it has {$activeCount} active student".($activeCount === 1 ? '' : 's').' enrolled. Deactivate or transfer them first.',
            ]);
        }

        $course->delete();

        return redirect()->route('admin.courses.index')->with('success', 'Course removed.');
    }

    // Syllabus, Base Price, and the per-course Quizzes/Flashcards/Tests/
    // Assignments checkboxes are no longer admin-editable here (client:
    // simplify the Details tab). Syllabus/Base Price just go unset for a
    // new course -- both already degrade gracefully where they're read
    // (Public/CourseDetail.tsx only renders a Syllabus section when one
    // exists; a course with no Base Price and no package would correctly
    // 422 at checkout with "no price set", which is why pricing now has
    // to come from at least one Package). The four enabled flags are
    // handled separately in store()/update() rather than here.
    private function validateCourse(Request $request): array
    {
        return $request->validate([
            'title' => 'required|string|max:255',
            'category_id' => 'nullable|exists:course_categories,id',
            'instructor_id' => 'nullable|exists:instructors,id',
            'description' => 'nullable|string',
            'hours' => 'nullable|integer|min:0',
            'status' => 'required|in:draft,published,hidden',
            'tags' => 'nullable|string|max:500',
            // 10MB -- client hit the old 2MB cap uploading an ordinary
            // course-card screenshot/graphic (not a photo needing
            // compression first, just a reasonably large PNG).
            'thumbnail' => 'nullable|image|max:10240',
        ]);
    }

    // Client: the admin form should only have one Description field, not a
    // separate Short + Full -- but course cards across the public site
    // (Home, Courses listing, Bundle detail) specifically read
    // short_description as their teaser text, and course_categories.
    // short_description is still a real, selected-by-name column in
    // PublicSiteController::courses(). Rather than touching every one of
    // those (and losing the clamped-teaser look those cards already have),
    // this derives it automatically from the one Description field on
    // every save, so the admin only ever types the long version.
    private function deriveShortDescription(?string $description): ?string
    {
        if (! $description) {
            return null;
        }

        // Strips this app's lightweight markdown syntax (RichTextArea.tsx:
        // **bold**, *italic*, ++underline++, ## heading, "- " bullets) so
        // the auto-generated teaser isn't littered with stray marks.
        $plain = preg_replace('/^#{1,6}\s*|^- |\+\+|[*_]/m', '', $description);
        $plain = trim(preg_replace('/\s+/', ' ', $plain));

        return mb_strlen($plain) > 160 ? mb_substr($plain, 0, 157).'...' : $plain;
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title);
        $slug = $base;
        $i = 1;
        while (Course::where('slug', $slug)->exists()) {
            $slug = "{$base}-".++$i;
        }

        return $slug;
    }

    // --- Packages --- pricing/access terms, kept owner/staff-only even
    // for a content manager assigned to this course.
    // "Packages" (admin reference screenshot) as a standalone top-level
    // page -- packages already have full CRUD nested in each course's edit
    // page (storePackage/updatePackage/destroyPackage below); this is just
    // an aggregate view across every course, reusing those same endpoints
    // rather than duplicating package CRUD logic.
    public function packagesIndex(): Response
    {
        return Inertia::render('Admin/Packages/Index', [
            'packages' => CoursePackage::with('course:id,title')->orderByDesc('id')->get(),
            'courses' => Course::orderBy('title')->get(['id', 'title']),
        ]);
    }

    public function storePackage(Request $request, Course $course)
    {
        abort_if($request->user()->hasRole('content_manager'), 403);

        $data = $request->validate([
            'name' => 'required|string|max:150',
            'modules' => 'required|array|min:1',
            'modules.*' => 'in:'.implode(',', Enrollment::ALL_MODULES),
            'description' => 'nullable|string|max:500',
            'price' => 'required|numeric|min:0',
            'validity_days' => 'nullable|integer|min:1',
        ]);

        $course->packages()->create($data + ['order' => $course->packages()->max('order') + 1, 'is_active' => true]);

        return back()->with('success', 'Package added.');
    }

    public function updatePackage(Request $request, CoursePackage $package)
    {
        abort_if($request->user()->hasRole('content_manager'), 403);

        $package->update($request->validate([
            'name' => 'required|string|max:150',
            'modules' => 'required|array|min:1',
            'modules.*' => 'in:'.implode(',', Enrollment::ALL_MODULES),
            'description' => 'nullable|string|max:500',
            'price' => 'required|numeric|min:0',
            'validity_days' => 'nullable|integer|min:1',
            'is_active' => 'boolean',
        ]));

        return back()->with('success', 'Package updated.');
    }

    public function destroyPackage(Request $request, CoursePackage $package)
    {
        abort_if($request->user()->hasRole('content_manager'), 403);

        $package->delete();

        return back()->with('success', 'Package removed.');
    }

    // --- Lessons ---
    //
    // Two content paths per type: video_youtube/link take a URL only;
    // pdf/audio/video_upload/document take an uploaded file. video_upload
    // is capped at 500MB / MP4-MOV-WEBM — see public/.user.ini for the
    // matching PHP-level upload_max_filesize/post_max_size raise, since
    // Laravel's own validation never runs if PHP rejects the upload first.
    public function storeLesson(Request $request, Course $course)
    {
        abort_unless($request->user()->canManageCourse($course), 403);

        $data = collect($request->validate($this->lessonRules($request, required: true, course: $course)))->except('file')->toArray();

        $data['file_path'] = $this->handleLessonFile($request);
        $data['video_import_status'] = $data['type'] === 'video_youtube' ? 'pending' : null;

        $lesson = $course->lessons()->create($data + ['order' => $course->lessons()->max('order') + 1]);
        ActivityLog::record('added', 'Lecture', $lesson->id, "Lecture \"{$lesson->title}\" was added to {$course->title}.", $course->id);

        if ($lesson->video_import_status === 'pending') {
            ImportYoutubeLessonVideo::dispatch($lesson->id);
        }

        return back()->with('success', $lesson->video_import_status === 'pending' ? 'Lesson added. Importing the video now; this can take a few minutes.' : 'Lesson added.');
    }

    public function updateLesson(Request $request, Lesson $lesson)
    {
        abort_unless($request->user()->canManageCourse($lesson->course), 403);

        $data = collect($request->validate($this->lessonRules($request, required: false, course: $lesson->course)))->except('file')->toArray();

        if ($newPath = $this->handleLessonFile($request)) {
            if ($lesson->file_path) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($lesson->file_path);
            }
            $data['file_path'] = $newPath;
        }

        // Re-import whenever the link changed, or a previous import never
        // finished (null) or failed -- re-saving unchanged is the admin's
        // way to retry a failed one, without a separate "Retry" endpoint.
        // Leaving a non-video_youtube type alone here either way: its
        // video_import_status stays whatever it already was (null for a
        // lesson that was never YouTube-sourced, or left in place if an
        // already-imported video_youtube lesson's file was simply
        // re-uploaded by hand through the File Upload path instead).
        $shouldImport = $data['type'] === 'video_youtube'
            && ! empty($data['external_url'])
            && ($data['external_url'] !== $lesson->external_url || ! in_array($lesson->video_import_status, ['pending', 'processing', 'ready'], true));
        if ($data['type'] === 'video_youtube') {
            $data['video_import_status'] = $shouldImport ? 'pending' : $lesson->video_import_status;
        } elseif ($lesson->type === 'video_youtube') {
            // Switched away from YouTube (e.g. to a manual File Upload) --
            // the import pipeline no longer applies to this lesson.
            $data['video_import_status'] = null;
            $data['video_import_error'] = null;
        }

        $lesson->update($data);
        ActivityLog::record('edited', 'Lecture', $lesson->id, "Lecture \"{$lesson->title}\" was updated.", $lesson->course_id);

        if ($shouldImport) {
            ImportYoutubeLessonVideo::dispatch($lesson->id);
        }

        return back()->with('success', $shouldImport ? 'Lesson updated. Importing the video now; this can take a few minutes.' : 'Lesson updated.');
    }

    public function destroyLesson(Request $request, Lesson $lesson)
    {
        abort_unless($request->user()->canManageCourse($lesson->course), 403);

        if ($lesson->file_path) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($lesson->file_path);
        }
        $lesson->delete();

        return back()->with('success', 'Lesson removed.');
    }

    // "Topics" in Tutor LMS terms — a named group lessons can be filed
    // under. Ungrouped (section_id null) lessons still render fine on the
    // student side, so this is additive and doesn't require backfilling
    // existing courses.
    public function storeSection(Request $request, Course $course)
    {
        abort_unless($request->user()->canManageCourse($course), 403);

        $data = $request->validate(['title' => 'required|string|max:150', 'description' => 'nullable|string|max:2000']);

        $section = $course->sections()->create($data + ['order' => $course->sections()->max('order') + 1]);
        ActivityLog::record('added', 'Topic', $section->id, "Topic \"{$section->title}\" was added.", $course->id);

        return back()->with('success', 'Section added.');
    }

    public function updateSection(Request $request, \App\Models\CourseSection $section)
    {
        abort_unless($request->user()->canManageCourse($section->course), 403);

        $section->update($request->validate(['title' => 'required|string|max:150', 'description' => 'nullable|string|max:2000']));
        ActivityLog::record('edited', 'Topic', $section->id, "Topic \"{$section->title}\" was updated.", $section->course_id);

        return back()->with('success', 'Section updated.');
    }

    public function destroySection(Request $request, \App\Models\CourseSection $section)
    {
        abort_unless($request->user()->canManageCourse($section->course), 403);

        // Lessons in this section aren't deleted -- they fall back to
        // ungrouped (section_id nullOnDelete handles this at the DB level
        // too, but we're explicit here since we're in the same request).
        $section->lessons()->update(['section_id' => null]);
        $section->delete();

        return back()->with('success', 'Section removed. Its lessons are now ungrouped.');
    }

    private function lessonRules(Request $request, bool $required, ?Course $course = null): array
    {
        $urlType = in_array($request->input('type'), ['video_youtube', 'link']);
        $fileRule = $urlType ? 'nullable' : ($required ? 'required' : 'nullable');

        return [
            'title' => 'required|string|max:255',
            'type' => 'required|in:pdf,audio,video_upload,video_youtube,document,link',
            'external_url' => $urlType ? 'required|string|max:500' : 'nullable|string|max:500',
            'section_id' => [
                'nullable',
                Rule::exists('course_sections', 'id')->where(fn ($q) => $course ? $q->where('course_id', $course->id) : $q),
            ],
            'file' => match ($request->input('type')) {
                'pdf' => "{$fileRule}|file|mimes:pdf|max:20480",
                'audio' => "{$fileRule}|file|mimes:mp3,wav,m4a|max:102400",
                'video_upload' => "{$fileRule}|file|mimes:mp4,mov,webm|max:512000",
                'document' => "{$fileRule}|file|mimes:doc,docx,ppt,pptx,pdf|max:51200",
                default => 'nullable',
            },
            'description' => 'nullable|string|max:1000',
            'is_free_preview' => 'boolean',
        ];
    }

    // Stored on the 'local' (private) disk, not 'public' -- lesson content
    // is often paid, and the public disk is a plain symlinked static
    // folder with no access control at all. Students reach these files
    // exclusively through Student\CourseController::lessonFile(), which
    // checks enrollment before streaming anything.
    private function handleLessonFile(Request $request): ?string
    {
        return $request->hasFile('file') ? $request->file('file')->store('lessons', 'local') : null;
    }
}
