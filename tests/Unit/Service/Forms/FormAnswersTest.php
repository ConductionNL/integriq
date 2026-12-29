<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Forms;

use OCA\Integriq\Service\Forms\FormAnswers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * FormAnswers keeps one submission's questions and answers as they were given.
 *
 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-answer-by-question-resolution-and-type-coercion-req-003
 */
#[CoversClass(\OCA\Integriq\Service\Forms\FormAnswers::class)]
final class FormAnswersTest extends TestCase {

	/**
	 * The questions and the answers come back unchanged and in their own order.
	 *
	 * @return void
	 */
	public function testItKeepsTheQuestionsAndAnswersAsGiven(): void {
		$questions = [
			['id' => 3, 'text' => 'Name'],
			['id' => 1, 'text' => 'Colours'],
		];
		$answers   = [
			['questionId' => 1, 'text' => 'red'],
			['questionId' => 3, 'text' => 'Anna'],
		];

		$form = new FormAnswers(questions: $questions, answers: $answers);

		$this->assertSame($questions, $form->questions);
		$this->assertSame($answers, $form->answers);
	}//end testItKeepsTheQuestionsAndAnswersAsGiven()

	/**
	 * A submission with nothing in it is two empty lists, not null.
	 *
	 * @return void
	 */
	public function testAnEmptySubmissionHoldsTwoEmptyLists(): void {
		$form = new FormAnswers(questions: [], answers: []);

		$this->assertSame([], $form->questions);
		$this->assertSame([], $form->answers);
	}//end testAnEmptySubmissionHoldsTwoEmptyLists()

	/**
	 * The two lists are read-only, so a resolver cannot change a submission while it looks answers up.
	 *
	 * @return void
	 */
	public function testTheListsAreReadOnly(): void {
		$this->assertTrue((new ReflectionProperty(FormAnswers::class, 'questions'))->isReadOnly());
		$this->assertTrue((new ReflectionProperty(FormAnswers::class, 'answers'))->isReadOnly());
	}//end testTheListsAreReadOnly()
}//end class
