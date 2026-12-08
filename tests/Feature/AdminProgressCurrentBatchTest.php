<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\StudentLessonProgress;
use App\Models\User;
use App\Models\ZoomBatch;
use App\Models\ZoomBatchMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('keeps earlier lesson completion visible in the student current batch progress report and export', function () {
    $admin = User::create(['name'=>'Progress Admin','email'=>'current-progress-admin@example.test','password'=>Hash::make('StrongPass123!'),'role'=>'admin']);
    $student = User::create(['name'=>'Transferred Learner','email'=>'current-progress-student@example.test','password'=>Hash::make('StrongPass123!'),'role'=>'student']);
    $oldBatch = ZoomBatch::create(['name'=>'Previous batch','status'=>'active']);
    $batch = ZoomBatch::create(['name'=>'New current batch','status'=>'active']);
    $membership = ZoomBatchMembership::create(['zoom_batch_id'=>$oldBatch->id,'student_id'=>$student->id,'status'=>'active','joined_at'=>now()->subDays(10)]);
    $category = Category::create(['name'=>'Transferred course','sort_order'=>1,'is_active'=>true]);
    $lesson = Lesson::create(['category_id'=>$category->id,'title'=>'Completed before transfer','sort_order'=>1,'is_published'=>true]);
    StudentLessonProgress::create(['student_id'=>$student->id,'lesson_id'=>$lesson->id,'is_completed'=>true,'completed_at'=>now()->subDays(8),'last_watched_at'=>now()->subDays(8)]);

    $this->actingAs($admin)->postJson("/api/admin/zoom/batches/{$oldBatch->id}/students/{$membership->id}/transfer", ['target_batch_id'=>$batch->id])->assertOk();
    expect(StudentLessonProgress::query()->where('student_id',$student->id)->where('lesson_id',$lesson->id)->where('is_completed',true)->count())->toBe(1);

    $this->getJson('/api/admin/progress?batch_id='.$batch->id)->assertOk()
        ->assertJsonPath('students.data.0.batch_name', $batch->name)
        ->assertJsonPath('students.data.0.lessons_completed', 1);

    $export = $this->get('/api/admin/progress?batch_id='.$batch->id.'&format=xlsx')->assertOk()->getContent();
    expect($export)->toStartWith("PK\x03\x04")->toContain('Completed before transfer')->toContain('Current batch');
});
