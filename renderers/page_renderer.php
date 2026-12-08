<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * @package    mod_coursework
 * @copyright  2017 University of London Computer Centre {@link https://www.cosector.com}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_coursework\ability;
use mod_coursework\forms\assessor_feedback_mform;
use mod_coursework\forms\choose_student_for_submission_mform;
use mod_coursework\forms\moderator_agreement_mform;
use mod_coursework\forms\plagiarism_flagging_mform;
use mod_coursework\forms\student_submission_form;
use mod_coursework\grade_judge;
use mod_coursework\models\coursework;
use mod_coursework\models\feedback;
use mod_coursework\models\moderation;
use mod_coursework\models\plagiarism_flag;
use mod_coursework\models\submission;
use mod_coursework\models\user;
use mod_coursework\submission_files;
use mod_coursework\router;

/**
 * Makes the pages
 */
class mod_coursework_page_renderer extends plugin_renderer_base {
    /**
     * @param feedback $feedback
     * @return string
     * @throws \core\exception\coding_exception
     */
    public function show_feedback_page($feedback) {
        $objectrenderer = $this->get_object_renderer();
        $this->page->set_title($feedback->get_page_title());
        $html = '';
        $html .= $this->output->header();
        $html .= $objectrenderer->render_feedback($feedback);
        $html .= $this->output->footer();
        return $html;
    }

    /**
     * Add the submission's first PDF to the template, with the annotator when there is a draft area to annotate in.
     *
     * @param stdClass $template
     * @param submission $submission
     * @param int|null $annotationsdraftitemid The marker's draft area for annotations, or null to only view the PDF
     */
    private function add_pdf_to_model(stdClass $template, submission $submission, ?int $annotationsdraftitemid = null) {
        $submissionfiles = $submission->get_submission_files();

        if (!$submissionfiles) {
            return;
        }

        if (!($file = $submissionfiles->get_first_pdf())) {
            return;
        }

        $template->showpdf = true;

        if ($submission->get_coursework()->enablepdfjs()) {
            $files = $submissionfiles->get_files();
            if ($annotationsdraftitemid) {
                // Markers annotate in their own draft area, which is saved with their feedback.
                $pdf = \local_pdfjs\output\pdf::for_annotating(
                    $files,
                    $submission->get_context(),
                    'mod_coursework',
                    $annotationsdraftitemid,
                    'coursework-markingform'
                );
            } else {
                $pdf = \local_pdfjs\output\pdf::for_viewing($files, $submission->get_context(), 'mod_coursework');
            }
            $template->pdfannotator = $this->output->render($pdf);
        } else {
            $template->pdfintro = get_string('pdfhelp', 'mod_coursework');
            $template->pdfurl = $this->get_object_renderer()->make_file_url($file);
        }
    }

    private function add_feedback_annotations(stdClass $template, submission $submission, $feedbacks = null) {
        if (!$submission->get_coursework()->enablepdfjs()) {
            return;
        }

        $template->feedbackannotators = [];

        foreach ($feedbacks as $feedback) {
            if (\local_pdfjs\local\lib::fetch_annotations($submission->get_context(), $feedback->id())) {
                $template->feedbackannotators[] = (object)[
                    'feedbackid' => $feedback->id,
                    'label' => $feedback->get_annotationtab_title(),
                    'annotator' => $this->output->render(\local_pdfjs\output\pdf::for_viewing(
                        $submission->get_submission_files()->get_files(),
                        $submission->get_context(),
                        'mod_coursework',
                        $feedback->id()
                    )),
                ];
            }
        }

        // Tabs are only needed when there is more than the submission to choose from.
        $template->hasfeedbackannotators = !empty($template->feedbackannotators);
    }

    /**
     * Show all feedback for the student's submission.
     * @param submission $submission
     * @return string
     */
    public function show_all_feedback_page(submission $submission) {
        $coursework = $submission->get_coursework();
        $pagename = get_string('submissionfor', 'coursework', $submission->get_allocatable_name());
        $this->page->set_title($pagename);

        // Template.
        $template = new stdClass();
        $template->title = $pagename;

        $this->add_pdf_to_model($template, $submission);
        $this->add_feedback_annotations($template, $submission, $submission->get_feedbacks());

        // Submission metadata.
        $template->submission = $this->get_object_renderer()->submission_metadata($submission, $coursework);

        // Advanced marking.
        $advancedmarking = $coursework->is_using_advanced_grading();

        // Is this a marking guide?
        $isguide = $advancedmarking && $coursework->is_using_marking_guide();

        // Initial assessor feedback.
        $previousfeedbacks = [];
        foreach ($submission->get_assessor_feedbacks() as $feedback) {
            $previousfeedbacks[$feedback->id] = $feedback;
        }

        // Different final grading method?
        $differentfinal = $coursework->finalstagegrading > 0;

        // Final agreed mark.
        $final = $submission->get_final_feedback();

        $template->feedback = [];
        $objrenderer = new mod_coursework_object_renderer($this->page, $this->target);

        if ($advancedmarking) {
            // If we are not using a different method at the end, we can append the final feedback here.
            if (!$differentfinal && $final) {
                $previousfeedbacks[$final->id] = $final;
            }
            // Advanced marking.
            $template->feedback[] = $this->render_comparison_view(
                $coursework,
                $previousfeedbacks,
                $isguide,
                false,
            );
            // If we ARE using a different method at the end, now we need to append that rendered correctly.
            if ($differentfinal && $final) {
                $template->feedback[] = $objrenderer->render_feedback($final, true, true);
            }
        } else {
            // Simple direct grading.
            // Here we can always just append the final feedback.
            if ($final) {
                $previousfeedbacks[$final->id] = $final;
            }

            foreach ($previousfeedbacks as $prev) {
                $template->feedback[] = $objrenderer->render_feedback($prev, true, true);
            }
        }

        // If there is an internal comment add that as well.
        if (
            $final &&
            $final->internalcomment &&
            has_any_capability(
                [
                    'mod/coursework:addagreedgrade',
                    'mod/coursework:addallocatedagreedgrade',
                    'mod/coursework:addinitialgrade',
                    'mod/coursework:viewallgradesatalltimes',
                    'mod/coursework:administergrades',
                ],
                $coursework->get_context()
            )
        ) {
            $template->feedback[] = $objrenderer->render_internal_comment($final->internalcomment, (int)$final->internalcommentformat);
        }

        $html = '';
        $html .= $this->output->header();
        $html .= $this->render_from_template('mod_coursework/feedback/all', $template);
        $html .= $this->output->footer();
        return $html;
    }

    /**
     * @param $submission
     * @return string
     * @throws \core\exception\coding_exception
     */
    public function show_viewpdf_page(submission $submission): string {
        $this->page->set_pagelayout('popup');

        $html = $this->output->header();

        if (!$submission->get_coursework()->enablepdfjs()) {
            throw new \core\exception\coding_exception(
                'Cannot show show_viewpdf_page without pdfjs present and enabled'
            );
        }

        $html .= $this->output->render(\local_pdfjs\output\pdf::for_viewing(
            $submission->get_submission_files()->get_files(),
            $submission->get_context(),
            'mod_coursework'
        ));

        $html .= $this->output->footer();
        return $html;
    }

    public function confirm_feedback_removal_page(feedback $teacherfeedback, $confirmurl) {
        global $SITE;

        $gradingtitle =
            get_string('markingfor', 'coursework', $teacherfeedback->get_submission()->get_allocatable_name());

        $this->page->set_pagelayout('standard');
        $this->page->navbar->add($gradingtitle);
        $this->page->set_title($SITE->fullname);
        $this->page->set_heading($SITE->fullname);

        echo $this->output->header();
        echo $this->output->confirm(get_string('confirmremovefeedback', 'mod_coursework'), $confirmurl, $this->page->url);
        echo $this->output->footer();
    }

    public function edit_moderation_page(moderation $moderatoragreement) {
        global $USER;

        $submission = $moderatoragreement->get_submission();

        $title = get_string('moderationfor', 'coursework', $submission->get_allocatable_name());
        $this->page->navbar->add($title);
        $this->page->set_title($title);

        $model = new stdClass();
        $model->allocatablename = $submission->get_allocatable_name();
        $model->feedbacks = [];

        $this->add_pdf_to_model($model, $submission);
        $this->add_feedback_annotations($model, $submission, $submission->get_assessor_feedbacks());

        // Submission metadata.
        $model->submission = $this->get_object_renderer()->submission_metadata($submission, $moderatoragreement->get_coursework());

        foreach ($submission->get_assessor_feedbacks() as $feedback) {
            $model->feedbacks[] = $this->get_object_renderer()->get_feedback_model($feedback, true);
        }

        if ($moderatoragreement->moderatorid !== $USER->id) {
            $model->moderator = fullname(core_user::get_user($moderatoragreement->moderatorid));
        }

        if (!empty($moderatoragreement->lasteditedby) && $moderatoragreement->lasteditedby !== $moderatoragreement->moderatorid) {
            $model->lasteditedby = fullname(core_user::get_user($moderatoragreement->lasteditedby));
            $model->timemodified = userdate($moderatoragreement->timemodified, '%a, %d %b %Y, %H:%M');
        }

        if ($moderatoragreement->persisted()) {
            $simpleform = new moderator_agreement_mform(
                $this->get_router()->get_path('update moderation', ['moderation' => $moderatoragreement]),
                ['moderation' => $moderatoragreement]
            );

            $moderatoragreement->modcomment = [
                'text' => $moderatoragreement->modcomment,
                'format' => $moderatoragreement->modcommentformat,
            ];

            $simpleform->set_data($moderatoragreement);
        } else {
            $simpleform = new moderator_agreement_mform(
                $this->get_router()->get_path('create moderation agreement', ['moderation' => $moderatoragreement]),
                ['moderation' => $moderatoragreement]
            );
        }
        $model->moderationform = $simpleform->render();

        echo $this->output->header();
        echo $this->render_from_template('mod_coursework/moderate', $model);
        echo $this->output->footer();
    }

    /**
     * @param coursework $coursework
     * @param user $student
     * @return stdClass Template data for rendering.
     * @throws \core\exception\moodle_exception
     * @throws coding_exception
     * @throws dml_exception
     */
    public function student_view_page($coursework, $student): stdClass {
        // Coursework not yet open for submissions.
        if (!$coursework->start_date_has_passed()) {
            $template = new stdClass();
            $template->startdate = $coursework->startdate;
            return $template;
        }

        // If coursework groups and the student is not in any group.
        if ($coursework->is_configured_to_have_group_submissions() && !$coursework->student_is_in_any_group($student)) {
            $template = new stdClass();
            $template->notingroup = true;
            return $template;
        }

        // $submission here means the existing stuff. Might be the group of the student. The only place where
        // it matters in in pre-populating the form, where it should be empty if this student did not submit
        // the files.
        $submission = $coursework->get_user_submission($student);
        if (!$submission) {
            $submission = $coursework->build_own_submission($student);
        }

        // This should probably not be in the renderer.
        if (
            $coursework->has_individual_autorelease_feedback_enabled() &&
            $coursework->individual_feedback_deadline_has_passed() &&
            !$submission->is_published() && $submission->ready_to_publish()
        ) {
            $submission->publish();
        }

        // WIP - student overview.
        $ability = new ability($student->id(), $coursework);

        if ($coursework->start_date_has_passed()) {
            // Main data.
            // TODO - feels odd. Why is this a seperate function?
            // Probably single function with data and buttons would be better?
            $template = $this->coursework_student_overview($submission);
            $template->cansubmit = true;

            // Buttons from here on down.
            // Add/Edit links.
            if ($ability->can('new', $submission)) {
                $template->editurl = $this->get_router()->get_path('new submission', ['submission' => $submission], true);
            } else if ($submission && $ability->can('edit', $submission)) {
                $template->editurl = $this->get_router()->get_path('edit submission', ['submission' => $submission], true);
            }

            // Finalise.
            if ($submission && $submission->id && $ability->can('finalise', $submission) && $submission->has_files()) {
                $template->final = $this->finalise_submission_button($coursework, $submission);
            }
        }

        if ((!$submission || !$submission->persisted()) && $ability->can('new', $submission)) {
            if ($coursework->start_date_has_passed()) {
                $template->submissionbutton = $this->new_submission_button($submission);
            }
        } else if ($submission && $ability->can('edit', $submission)) {
            $template->submissionbutton = $this->edit_submission_button($coursework, $submission);
        }

        return $template;
    }

    /**
     * Makes the HTML interface that allows us to specify what student we wish to display the submission form for.
     * This has to come first so that we can load the student submission form with the relevant student id.
     *
     * @param int $coursemoduleid
     * @param choose_student_for_submission_mform $chooseform
     * @return string HTML
     * @throws \core\exception\coding_exception
     */
    public function choose_student_to_submit_for($coursemoduleid, $chooseform) {
        // Drop down to choose the student if we have no student id.
        // We don't really need to process this form, we just get the studentid as a param and use it.

        $html = $this->output->header();

        $chooseform->set_data(['cmid' => $coursemoduleid]);
        ob_start(); // Forms library echos stuff.
        $chooseform->display();
        $html .= ob_get_contents();
        ob_end_clean();

        $html .= $this->output->footer();

        return $html;
    }

    /**
     * Prepare and render feedback editing page.
     *
     * @param feedback $feedback The feedback object being processed.
     * @param assessor_feedback_mform $simpleform The marking form to display.
     * @return void
     * @throws coding_exception
     * @throws dml_exception
     */
    public function edit_feedback_page(feedback $feedback, assessor_feedback_mform $simpleform) {
        $coursework = $feedback->get_coursework();
        $submission = $feedback->get_submission();
        $pagename = get_string('submissionfor', 'coursework', $submission->get_allocatable_name());
        $this->page->set_title($pagename);

        // Template.
        $template = new stdClass();
        $template->title = $pagename;

        $this->add_pdf_to_model($template, $submission, $simpleform->get_annotations_draftitemid());

        // Submission metadata.
        $template->submission = $this->get_object_renderer()->submission_metadata($submission, $coursework);

        // Advanced marking.
        $advancedmarking = $coursework->is_using_advanced_grading();
        // Is this a marking guide?
        $isguide = $advancedmarking && $coursework->is_using_marking_guide();

        // Does user want to enter grades as percentages?
        $template->percentgradesallowed = $isguide && $coursework->allowenterguidegradesaspercent;
        $template->enterpercentgrades = $template->percentgradesallowed
            && get_user_preferences('coursework_guide_enter_percent_grades', false);

        // Agreement stage.
        if ($feedback->stageidentifier == 'final_agreed_1') {
            $previousfeedbacks = $submission->get_assessor_feedbacks();
            if (!empty($previousfeedbacks)) {
                if ($advancedmarking) {
                    // Advanced marking.
                    $template->previousfeedback = $this->render_comparison_view(
                        $coursework,
                        $previousfeedbacks,
                        $isguide
                    );
                } else {
                    // Simple direct grading.
                    $renderedlist = [];
                    $objrenderer = new mod_coursework_object_renderer($this->page, $this->target);
                    foreach ($previousfeedbacks as $prev) {
                        $renderedlist[] = $objrenderer->render_feedback($prev, false, true);
                    }
                    $template->previousfeedback = implode('', $renderedlist);
                }

                $template->mainanotatoreditable = true;
                $template->submissionlabel = get_string('agreeannotations', 'mod_coursework');

                $this->add_feedback_annotations($template, $submission, $previousfeedbacks);
            }
        }

        // Output all the things.
        // Form part.
        $template->markingform = $simpleform->render();

        $this->page->requires->js_call_amd('mod_coursework/number_input_scroll', 'init');

        if ($advancedmarking) {
            if ($isguide) {
                $this->page->requires->js_call_amd(
                    'mod_coursework/marking_guide',
                    'init',
                    [
                        'markString' => get_string('mark', 'coursework'),
                        'enterPercentGrades' => $template->enterpercentgrades,
                        'percentGradesAllowed' => $template->percentgradesallowed,
                    ]
                );
            } else {
                $this->page->requires->js_call_amd(
                    'mod_coursework/rubric',
                    'init'
                );
            }
        }

        // Standard bit.
        echo $this->output->header();
        echo $this->render_from_template('mod_coursework/marking/main', $template);
        echo $this->output->footer();
    }

    /**
     * Agree feedback - output markers feedback in mustache.
     *
     * @param coursework $coursework
     * @param feedback[] $previousfeedbacks Array of feedback objects.
     * @param bool $isguide
     * @return string HTML.
     */
    protected function render_comparison_view(
        coursework $coursework,
        array $previousfeedbacks,
        bool $isguide,
        bool $editing = true
    ): string {
        $gradingcontroller = $coursework->get_advanced_grading_active_controller();
        $gradingdefinition = $gradingcontroller->get_definition();
        $criteria = $isguide ? $gradingdefinition->guide_criteria : $gradingdefinition->rubric_criteria;
        $markersdata = [];
        foreach ($previousfeedbacks as $feedback) {
            // Use controller to get instances for specific feedback.
            $instance = $gradingcontroller->get_current_instance($feedback->assessorid, $feedback->id);

            if ($instance) {
                $filling = $isguide ? $instance->get_guide_filling() : $instance->get_rubric_filling();
                $markerobj = new stdClass();
                $markerobj->label = ($feedback->stageidentifier == 'final_agreed_1') ?
                    get_string('agreedmark', 'mod_coursework') :
                    get_string('marker', 'mod_coursework') . " " . feedback::get_assessor_stage_no($feedback->stageidentifier);
                $markerobj->fillings = $filling['criteria'] ?? [];
                $markerobj->stage = $feedback->stageidentifier;
                if ($files = $feedback->get_feedback_files()) {
                    $objrenderer = $this->get_object_renderer();
                    $markerobj->feedbackfileshtml = $objrenderer->render_feedback_files(new mod_coursework_feedback_files($files));
                }
                $markerobj->feedbackcomment = format_text($feedback->feedbackcomment, $feedback->feedbackcommentformat);
                $markersdata[(int)feedback::get_assessor_stage_no($feedback->stageidentifier)] = $markerobj;
            }
        }

        // Sort so that Agreed is first.
        ksort($markersdata);

        // Then re-do the keys incase they don't start at 0, cos Mustache.
        $markersdata = array_values($markersdata);

        $template = new stdClass();
        $template->reviewcriteria = [];
        $template->method = $coursework->get_advanced_grading_method();
        // "0" in this context means the same through all stages. So anything higher means use a different one.
        $template->differentfinalgradingmethod = ($coursework->finalstagegrading > 0);

        foreach ($criteria as $criterion) {
            $criterionitem = new stdClass();
            $criterionitem->name = $isguide ? $criterion['shortname'] : $criterion['description'];
            $criterionitem->markers = [];

            foreach ($markersdata as $markerinfo) {
                $marker = new stdClass();
                $marker->stage = $markerinfo->stage;
                $marker->label = $markerinfo->label;
                $marker->score = 0;
                $marker->maxscore = 0;
                $marker->remark = '';

                $currentfilling = null;
                foreach ($markerinfo->fillings as $fill) {
                    if ($fill['criterionid'] == $criterion['id']) {
                        $currentfilling = $fill;
                        break;
                    }
                }

                if ($isguide) {
                    $marker->maxscore = (float)($criterion['maxscore'] ?? 0);
                    $marker->score = $currentfilling ? (float)($currentfilling['score'] ?? 0) : 0;
                    $marker->remark = $currentfilling ? format_text($currentfilling['remark'], FORMAT_HTML) : '';
                } else if ($template->method === 'rubric_ranges') {
                    $marker->maxscore = (float)($criterion['points'] ?? 0);
                    if ($criterion['isranged']) {
                        $marker->score = $currentfilling ? (float)($currentfilling['grade'] ?? 0) : 0;
                    } else {
                        $marker->score = $currentfilling ? (float) $criterion['levels'][$currentfilling['levelid']]['score'] ?? 0 : 0;
                    }
                    $marker->remark = $currentfilling ? format_text($currentfilling['remark'], FORMAT_HTML) : '';
                } else {
                    foreach ($criterion['levels'] as $level) {
                        $lvlscore = (float)$level['score'];
                        if ($lvlscore > $marker->maxscore) {
                            $marker->maxscore = $lvlscore;
                        }
                        if ($currentfilling && $currentfilling['levelid'] == $level['id']) {
                            $marker->score = $lvlscore;
                            $marker->remark = format_text($currentfilling['remark'] ?? '', FORMAT_HTML);
                        }
                    }
                }

                // Allow copying this marker's criterion mark and remark into the agreed form,
                // when the agreed stage uses the same method.
                if (
                    $currentfilling
                    && !$template->differentfinalgradingmethod
                    && !str_starts_with($markerinfo->stage, 'final_agreed')
                    && $editing
                ) {
                    $marker->copytoagreed = (object)[
                        'score' => $marker->score,
                        'remark' => $currentfilling['remark'] ?? '',
                        'arialabel' => get_string('copytoagreedlabel', 'mod_coursework', (object)[
                            'marker' => $markerinfo->label,
                            'criterion' => $criterionitem->name,
                        ]),
                    ];
                }

                $percentraw = ($marker->maxscore > 0) ? ($marker->score / $marker->maxscore) * 100 : 0;
                $marker->percent = (int)round($percentraw);
                $marker->fillingid = $currentfilling['levelid'] ?? null;
                $criterionitem->markers[] = $marker;
            }
            $template->reviewcriteria[] = $criterionitem;
        }

        $template->markersdata = $markersdata;
        return $this->render_from_template('mod_coursework/marking/review', $template);
    }

    /**
     * Return submission output data for Mustache.
     *
     * @param submission $submission
     * @return stdClass
     * @throws coding_exception
     * @throws dml_exception
     */
    private function coursework_student_overview($submission): stdClass {
        $template = new stdClass();
        $this->add_submission_status($template, $submission);
        $coursework = $submission->get_coursework();

        $files = $submission->get_submission_files();
        $template->file = $this->get_object_renderer()
            ->render_submission_files_with_plagiarism_links(new mod_coursework_submission_files($files));

        // Date.
        if ($submission->persisted()) {
            $template->date = $submission->time_submitted();
        }

        // Was the submission late?
        if ($lateseconds = $submission->was_late()) {
            $template->late = format_time($lateseconds) . " " . strtolower(get_string('late', 'mod_coursework'));
        }

        // Mark.
        if ($submission->is_published()) {
            $judge = new grade_judge($coursework);
            $gradeforgradebook = $submission->get_grade_capped_by_submission_time();
            $template->mark = $judge->grade_to_display($gradeforgradebook);
        }

        // Group submission.
        if (
            $coursework->is_configured_to_have_group_submissions()
            && $submission->persisted()
            && $groupsubmitter = user::get_cached_object_from_id($submission->lastupdatedby)
        ) {
            $template->groupsubmitter = $groupsubmitter->name();
        }

        return $template;
    }

    /**
     * Return submission page.
     *
     * @param student_submission_form $submitform
     * @param submission $submission
     * @param bool $isnew
     * @throws ReflectionException
     * @throws \core\exception\coding_exception
     * @throws \core\exception\moodle_exception
     * @throws coding_exception
     * @throws moodle_exception
     */
    public function submission_page($submitform, $submission, $isnew = true) {
        $template = new stdClass();

        $title = $submission->get_coursework()->is_configured_to_have_group_submissions()
            ? ($isnew ? 'addgroupsubmission' : 'editgroupsubmission')
            : ($isnew ? 'addyoursubmission' : 'edityoursubmission');
        $this->page->set_title(get_string($title, 'mod_coursework'));
        $template->title = get_string($title, 'mod_coursework');

        $coursework = $submission->get_coursework();
        $template->markingguideurl = mod_coursework_object_renderer::get_marking_guide_url($coursework);

        if ($submission->get_coursework()->deadline_has_passed() && !$submission->has_valid_extension()) {
            $template->late = true;
        }

        if ($coursework->plagiarism_disclosure_required()) {
            $template->plagiarism = plagiarism_print_disclosure($submission->get_coursework()->get_coursemodule_id());
        } else {
            if ($submission->get_coursework()->early_finalisation_allowed()) {
                $template->finalise = true;
            }
            $template->form = $submitform->render();
        }

        echo $this->output->header();
        echo $this->render_from_template('mod_coursework/submission_page', $template);
        echo $this->output->footer();
    }

    /**
     * @return router
     */
    protected function get_router() {
        return router::instance();
    }

    /**
     * Shows the interface for a teacher to
     *
     * @param $student
     * @param student_submission_form $submitform
     * @return string
     * @throws \core\exception\coding_exception
     * @throws coding_exception
     */
    public function submit_on_behalf_of_student_interface($student, $submitform) {
        // Allow submission on behalf of the student.

        $html = $this->output->header();

        $title = get_string('submitonbehalfofstudent', 'mod_coursework', fullname($student));
        $html .= html_writer::start_tag('h3');
        $html .= $title;
        $html .= html_writer::end_tag('h3');

        ob_start(); // Forms library echos stuff.
        $submitform->display();
        $html .= ob_get_contents();
        ob_end_clean();

        $html .= $this->output->footer();

        return $html;
    }

    /**
     * @return renderer_base
     */
    private function get_object_renderer() {
        return $this->page->get_renderer('mod_coursework', 'object');
    }

    /**
     * @param coursework $coursework
     * @param submission $submission
     * @return string
     * @throws coding_exception
     */
    protected function finalise_submission_button($coursework, $submission) {

        $html = '<div>';

        $html .= '<p class="small">' . get_string('finalise_button_info', 'mod_coursework') . '</p>';

        $stringname = $coursework->is_configured_to_have_group_submissions() ? 'finalisegroupsubmission' : 'finaliseyoursubmission';
        $finalisesubmissionpath =
            $this->get_router()->get_path('finalise submission', ['submission' => $submission], true);
        $finalisesubmissionpath->param('sesskey', sesskey());
        $button = new single_button($finalisesubmissionpath, get_string($stringname, 'mod_coursework'), 'post', single_button::BUTTON_SUCCESS);
        $button->add_confirm_action(get_string('finalise_button_confirm', 'mod_coursework'));
        $button->class = 'd-block';
        $html .= $this->output->render($button);

        $html .= '</div>';

        return $html;
    }

    /**
     * Return an object suitable for rendering in a Mustache template.
     *
     * @param coursework $coursework
     * @param submission $submission
     * @return stdClass with 'label' and 'url' properties.
     * @throws \core\exception\moodle_exception
     * @throws coding_exception
     */
    protected function edit_submission_button($coursework, $submission) {
        $submissionbutton = new stdClass();

        $submissionbutton->label = get_string(
            $coursework->is_configured_to_have_group_submissions() ? 'editgroupsubmission' : 'edityoursubmission',
            'mod_coursework'
        );
        $submissionbutton->url = $this->get_router()->get_path('edit submission', ['submission' => $submission], true);
        return $submissionbutton;
    }

    /**
     * Return an object suitable for rendering in a Mustache template.
     *
     * @param submission $submission
     * @return stdClass with 'label' and 'url' properties.
     * @throws \core\exception\moodle_exception
     * @throws coding_exception
     */
    protected function new_submission_button($submission): stdClass {
        $submissionbutton = new stdClass();
        $submissionbutton->label = get_string(
            $submission->get_coursework()->is_configured_to_have_group_submissions() ? 'addgroupsubmission' : 'addyoursubmission',
            'mod_coursework'
        );
        $submissionbutton->url = $this->get_router()->get_path('new submission', ['submission' => $submission], true);
        return $submissionbutton;
    }

    /**
     * Form to upload CSV
     *
     * @param $uploadform
     * @param $csvtype - type will be used to create lang string
     * @return string
     * @throws coding_exception
     */
    public function csv_upload($uploadform, $csvtype) {

        $html = $this->output->header();

        $title = get_string($csvtype, 'mod_coursework');
        $html .= html_writer::start_tag('h3');
        $html .= $title;
        $html .= html_writer::end_tag('h3');

         $html .= $uploadform->display();

        $html .= $this->output->footer();

        return $html;
    }

    /**
     * Ask the uploader to confirm granting the marker role to teaching staff listed in an allocations file.
     *
     * @param stdClass[] $users users who need the marker role.
     * @param string $rolename name of the role that will be assigned.
     * @param moodle_url $confirmurl posts the confirmation.
     * @param moodle_url $cancelurl returns to the upload form.
     * @return string
     */
    public function confirm_marker_role_assignment(
        array $users,
        string $rolename,
        moodle_url $confirmurl,
        moodle_url $cancelurl,
    ): string {
        $identifier = get_config('mod_coursework', 'allocation_identifier');
        $items = array_map(
            fn(stdClass $user): string => s(fullname($user) . ' (' . $user->$identifier . ')'),
            $users,
        );
        $message = html_writer::tag('p', get_string('markerroleconfirmintro', 'mod_coursework', s($rolename)))
            . html_writer::alist($items)
            . html_writer::tag('p', get_string('markerroleconfirmquestion', 'mod_coursework', s($rolename)));

        $continue = new single_button(
            $confirmurl,
            get_string('markerroleconfirm', 'mod_coursework'),
            'post',
            single_button::BUTTON_PRIMARY,
        );

        return $this->output->header()
            . $this->output->confirm($message, $continue, $cancelurl)
            . $this->output->footer();
    }

    /**
     * Information about upload results, errors etc
     *
     * @param $processingresults
     * @param $csvcontent
     * @param $csvtype - type will be used to create lang string
     * @return string
     * @throws coding_exception
     */
    public function process_csv_upload($processingresults, $csvcontent, $csvtype) {
        $html = $this->output->header();

        // Likely to get string key 'processmarkingsheetupload' or 'processallocationsupload'.
        $title = get_string('process' . $csvtype, 'mod_coursework');
        $html .= html_writer::start_tag('h3');
        $html .= $title;
        $html .= html_writer::end_tag('h3');
        $html .= html_writer::start_tag('p');
        $html .= get_string('process' . $csvtype . 'desc', 'mod_coursework');
        $html .= html_writer::end_tag('p');

        $html .= html_writer::start_tag('p');

        if (!empty($processingresults)) {
            $html .= get_string('followingerrors', 'mod_coursework') . "<br />";
            if (!is_array($processingresults)) {
                $html .= $processingresults . "<br />";
            } else {
                foreach ($processingresults as $line => $error) {
                    $line = $line + 1;
                    if ($error !== true) {
                        $html .= "Record " . $line . ": " . $error . "<br />";
                    }
                }
            }
            $html .= html_writer::end_tag('p');
        } else {
            $html .= get_string('noallocationerrorsfound', 'mod_coursework');
        }

        $html .= html_writer::tag('p', html_writer::link($this->page->url, $this->page->heading));
        $html .= html_writer::tag('p', html_writer::link('/mod/coursework/view.php?id=' . $this->page->cm->id, get_string('continuetocoursework', 'coursework')));

        $html .= $this->output->footer();

        return $html;
    }

    public function feedback_upload($form) {

        $html = $this->output->header();

        $title = get_string('feedbackupload', 'mod_coursework');
        $html .= html_writer::start_tag('h3');
        $html .= $title;
        $html .= html_writer::end_tag('h3');

        $html .= $form->display();

        $html .= $this->output->footer();

        return $html;
    }

    public function process_feedback_upload($processingresults) {
        $title = get_string('feedbackuploadresults', 'mod_coursework');

        $this->page->set_pagelayout('standard');
        $this->page->navbar->add($title);

        $html = $this->output->header($title);

        $html .= html_writer::start_tag('h3');
        $html .= $title;
        $html .= html_writer::end_tag('h3');

        $html .= html_writer::start_tag('p');
        $html .= get_string('feedbackuploadresultsdesc', 'mod_coursework');
        $html .= html_writer::end_tag('p');

        $html .= html_writer::start_tag('p');

        if (!empty($processingresults)) {
            $html .= get_string('fileuploadresults', 'mod_coursework') . "<br />";
            foreach ($processingresults as $file => $result) {
                $html .= get_string('fileuploadresult', 'mod_coursework', ['filename' => $file, 'result' => $result]) . "<br />";
            }
            $html .= html_writer::end_tag('p');
        } else {
            $html .= get_string('nofilesfound', 'mod_coursework');
        }

        $html .= html_writer::tag('p', html_writer::link('/mod/coursework/view.php?id=' . $this->page->cm->id, get_string('continuetocoursework', 'coursework')));

        $html .= $this->output->footer();

        return $html;
    }

    /**
     * View a summary listing of all courseworks in the current course.
     *
     * @param $courseid
     * @return string
     * @throws \core\exception\moodle_exception
     * @throws coding_exception
     * @throws dml_exception
     * @throws moodle_exception
     */
    public function view_course_index($courseid) {
        global $CFG, $DB, $USER;
        $o = '';
        $course = $DB->get_record('course', ['id' => $courseid]);
        $strplural = get_string('modulenameplural', 'assign');
        if (!get_coursemodules_in_course('coursework', $course->id, 'm.deadline')) {
            $o .= $this->get_renderer()->notification(get_string('thereareno', 'moodle', $strplural));
            $o .= $this->get_renderer()->continue_button(new moodle_url('/course/view.php', ['id' => $course->id]));
            return $o;
        }
        $usesections = course_format_uses_sections($course->format);
        $modinfo = get_fast_modinfo($course);
        if ($usesections) {
            $sections = $modinfo->get_section_info_all();
        }
        $table = new html_table();
        // table headers
        $formatname = course_get_format($course)->get_format();
        $table->head = [ucfirst($formatname), 'Courseworks', 'Deadline', 'Submission', 'Grade'];

        $currentsection = '';
        $printsection = '';
        foreach ($modinfo->instances['coursework'] as $cm) {
            if (!$cm->uservisible) {
                continue;
            }
            $coursework = coursework::get_from_id($cm->instance);
            if ($usesections && $cm->sectionnum) {
                $sectionname = get_section_name($course, $sections[$cm->sectionnum]);
                if ($sectionname !== $currentsection) {
                    if ($sectionname) {
                        $printsection = $sectionname;
                    }
                    $currentsection = $sectionname;
                } else {
                    $printsection = '';
                }
            }

            $submitted = '';
            $timedue = ($coursework->deadline) ? date('l, d F Y, h:i A', $coursework->deadline) : "No deadline";
            if ($coursework->can_grade()) {
                // teachers
                $submitted = count($coursework->get_all_submissions());
            } else if ($coursework->can_submit()) {
                // Students
                if ($coursework->usegroups) {
                    $allocatable = $coursework->get_coursework_group_from_user_id($USER->id);
                } else {
                    $allocatable = user::get_from_id($USER->id);
                }
                if ($allocatable) {
                    $timedue = $coursework->get_allocatable_deadline($allocatable->id); // get deadline based on user taking into considerations personal deadline and extension
                    $timedue = ($timedue) ? date('l, d F Y, h:i A', $timedue) : "No deadline";
                    $usersubmission = $coursework->get_user_submission($allocatable);
                    if ($usersubmission) {
                        $submitted = $usersubmission->get_status_text();
                    } else {
                        $submitted = get_string('statusnotsubmitted', 'coursework');
                    }
                } else {
                    // message that student is not in the group
                    $submitted = "Not in group, can't submit";
                }
            }
            $gradinginfo = grade_get_grades($course->id, 'mod', 'coursework', $cm->instance, $USER->id);
            if (
                isset($gradinginfo->items[0]->grades[$USER->id]) &&
                !$gradinginfo->items[0]->grades[$USER->id]->hidden
            ) {
                $grade = $gradinginfo->items[0]->grades[$USER->id]->str_grade;
            } else {
                $grade = '-';
            }
            $url = $CFG->wwwroot . '/mod/coursework/view.php';
            $link = "<a href=\"{$url}?id={$coursework->coursemodule->id}\">{$coursework->name}</a>";
            $table->data[] = [
                'sectionname' => $printsection,
                'cmname' => $link,
                'timedue' => $timedue,
                'submissioninfo' => $submitted,
                'gradeinfo' => $grade];
        }
        return html_writer::table($table);
    }

    /**
     * Populate template object properties with values for this submission
     * suitable for rendering with a Mustache template.
     *
     * @param stdClass $template Existing data object to be rendered.
     * @param submission $submission Submission instance whose status is to be
     * displayed.
     * @throws coding_exception
     */
    private function add_submission_status(stdClass $template, submission $submission): void {
        $template->submission = new stdClass();

        switch ($submission->get_state(true)) {
            case submission::NOT_SUBMITTED:
                $template->submission->badge = 'bg-warning text-dark';
                $template->submission->status = get_string('statusnotsubmitted', 'mod_coursework');
                break;

            case submission::SUBMITTED:
                $template->submission->badge = 'bg-warning text-dark';

                if ($submission->get_coursework()->allowearlyfinalisation) {
                    $template->submission->status = get_string('statusnotsubmitted', 'mod_coursework');
                } else {
                    $template->submission->status = get_string('submitted', 'mod_coursework');
                }

                break;

            case submission::FINALISED:
                $template->submission->badge = 'bg-warning text-dark';
                $template->submission->status = get_string('submitted', 'mod_coursework');
                break;

            case submission::PARTIALLY_GRADED:
            case submission::FULLY_GRADED:
            case submission::FINAL_GRADED:
                $template->submission->badge = 'bg-warning text-dark';
                $template->submission->status = get_string('statusinmarking', 'mod_coursework');

                break;

            case submission::PUBLISHED:
                $template->submission->badge = 'bg-success text-white';
                $template->submission->status = get_string('statusreleased', 'mod_coursework');
                break;
        }
    }
}
