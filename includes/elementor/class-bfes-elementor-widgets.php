<?php
/**
 * Elementor widgets: the same four pieces as the blocks (BFES_Blocks), with Elementor's own controls. Loaded only
 * when Elementor is active.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

abstract class BFES_Elementor_Widget extends \Elementor\Widget_Base {

	/** The block / shortcode this widget renders. */
	abstract protected function block();

	public function get_categories() {
		return array( 'event-suite' );
	}

	public function get_keywords() {
		return array( 'event', 'tickets', 'artistlab' );
	}

	protected function event_control( $key = 'id', $current = true ) {
		$this->add_control( $key, array(
			'label'   => __( 'Event', 'artistlab-event-tickets-check-in' ),
			'type'    => \Elementor\Controls_Manager::SELECT,
			'options' => BFES_Blocks::event_options( $current ),
			'default' => $current ? '0' : '',
		) );
	}

	protected function render() {
		$html = BFES_Blocks::render( $this->block(), (array) $this->get_settings_for_display() );
		if ( '' === trim( $html ) && \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			$html = '<p class="bfes-block-empty">' . esc_html__( 'Choose an event in the widget settings.', 'artistlab-event-tickets-check-in' ) . '</p>';
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- rendered by ArtistLab Event Tickets's shortcodes.
	}
}

final class BFES_Elementor_Events extends BFES_Elementor_Widget {
	protected function block() { return 'events'; }
	public function get_name() { return 'bfes-events'; }
	public function get_title() { return __( 'Event list', 'artistlab-event-tickets-check-in' ); }
	public function get_icon() { return 'eicon-posts-grid'; }
	protected function register_controls() {
		$this->start_controls_section( 'content', array( 'label' => __( 'Event list', 'artistlab-event-tickets-check-in' ) ) );
		$this->add_control( 'when', array( 'label' => __( 'Which events', 'artistlab-event-tickets-check-in' ), 'type' => \Elementor\Controls_Manager::SELECT, 'options' => array( 'upcoming' => __( 'Upcoming', 'artistlab-event-tickets-check-in' ), 'past' => __( 'Past', 'artistlab-event-tickets-check-in' ) ), 'default' => 'upcoming' ) );
		$this->add_control( 'city', array( 'label' => __( 'City (optional)', 'artistlab-event-tickets-check-in' ), 'type' => \Elementor\Controls_Manager::TEXT ) );
		$cats = array( '' => __( 'All', 'artistlab-event-tickets-check-in' ) );
		foreach ( get_terms( array( 'taxonomy' => BFES_Events::TAXONOMY, 'hide_empty' => false ) ) as $t ) {
			if ( $t instanceof WP_Term ) {
				$cats[ $t->slug ] = $t->name;
			}
		}
		$this->add_control( 'category', array( 'label' => __( 'Category (optional)', 'artistlab-event-tickets-check-in' ), 'type' => \Elementor\Controls_Manager::SELECT, 'options' => $cats, 'default' => '' ) );
		$this->add_control( 'limit', array( 'label' => __( 'How many', 'artistlab-event-tickets-check-in' ), 'type' => \Elementor\Controls_Manager::NUMBER, 'min' => 1, 'max' => 48, 'default' => 12 ) );
		$this->end_controls_section();
	}
}

final class BFES_Elementor_Tickets extends BFES_Elementor_Widget {
	protected function block() { return 'tickets'; }
	public function get_name() { return 'bfes-tickets'; }
	public function get_title() { return __( 'Ticket box', 'artistlab-event-tickets-check-in' ); }
	public function get_icon() { return 'eicon-cart'; }
	protected function register_controls() {
		$this->start_controls_section( 'content', array( 'label' => __( 'Ticket box', 'artistlab-event-tickets-check-in' ) ) );
		$this->event_control();
		$this->end_controls_section();
	}
}

final class BFES_Elementor_Button extends BFES_Elementor_Widget {
	protected function block() { return 'button'; }
	public function get_name() { return 'bfes-button'; }
	public function get_title() { return __( 'Get tickets button', 'artistlab-event-tickets-check-in' ); }
	public function get_icon() { return 'eicon-button'; }
	protected function register_controls() {
		$this->start_controls_section( 'content', array( 'label' => __( 'Get tickets button', 'artistlab-event-tickets-check-in' ) ) );
		$this->event_control();
		$this->add_control( 'label', array( 'label' => __( 'Button text', 'artistlab-event-tickets-check-in' ), 'type' => \Elementor\Controls_Manager::TEXT, 'placeholder' => __( 'Get tickets', 'artistlab-event-tickets-check-in' ) ) );
		$this->add_control( 'align', array( 'label' => __( 'Alignment', 'artistlab-event-tickets-check-in' ), 'type' => \Elementor\Controls_Manager::CHOOSE, 'options' => array( 'left' => array( 'title' => __( 'Left', 'artistlab-event-tickets-check-in' ), 'icon' => 'eicon-text-align-left' ), 'center' => array( 'title' => __( 'Centre', 'artistlab-event-tickets-check-in' ), 'icon' => 'eicon-text-align-center' ), 'right' => array( 'title' => __( 'Right', 'artistlab-event-tickets-check-in' ), 'icon' => 'eicon-text-align-right' ) ) ) );
		$this->end_controls_section();
	}
}

final class BFES_Elementor_Speakers extends BFES_Elementor_Widget {
	protected function block() { return 'speakers'; }
	public function get_name() { return 'bfes-speakers'; }
	public function get_title() { return __( 'Speakers and organisers', 'artistlab-event-tickets-check-in' ); }
	public function get_icon() { return 'eicon-person'; }
	protected function register_controls() {
		$this->start_controls_section( 'content', array( 'label' => __( 'Speakers and organisers', 'artistlab-event-tickets-check-in' ) ) );
		$this->add_control( 'event', array( 'label' => __( 'Event', 'artistlab-event-tickets-check-in' ), 'type' => \Elementor\Controls_Manager::SELECT, 'options' => array( '0' => __( 'Everyone (not one event)', 'artistlab-event-tickets-check-in' ) ) + BFES_Blocks::event_options( false ), 'default' => '0' ) );
		$this->add_control( 'role', array( 'label' => __( 'Who', 'artistlab-event-tickets-check-in' ), 'type' => \Elementor\Controls_Manager::SELECT, 'options' => array( 'speaker' => __( 'Speakers', 'artistlab-event-tickets-check-in' ), 'organiser' => __( 'Organisers', 'artistlab-event-tickets-check-in' ) ), 'default' => 'speaker' ) );
		$this->end_controls_section();
	}
}

final class BFES_Elementor_Calendar extends BFES_Elementor_Widget {
	protected function block() { return 'calendar'; }
	public function get_name() { return 'bfes-calendar'; }
	public function get_title() { return __( 'Event calendar', 'artistlab-event-tickets-check-in' ); }
	public function get_icon() { return 'eicon-calendar'; }
	protected function register_controls() {
		$this->start_controls_section( 'content', array( 'label' => __( 'Event calendar', 'artistlab-event-tickets-check-in' ) ) );
		$cats = array( '' => __( 'All', 'artistlab-event-tickets-check-in' ) );
		foreach ( get_terms( array( 'taxonomy' => BFES_Events::TAXONOMY, 'hide_empty' => false ) ) as $t ) {
			if ( $t instanceof WP_Term ) {
				$cats[ $t->slug ] = $t->name;
			}
		}
		$this->add_control( 'category', array( 'label' => __( 'Category (optional)', 'artistlab-event-tickets-check-in' ), 'type' => \Elementor\Controls_Manager::SELECT, 'options' => $cats, 'default' => '' ) );
		$this->add_control( 'city', array( 'label' => __( 'City (optional)', 'artistlab-event-tickets-check-in' ), 'type' => \Elementor\Controls_Manager::TEXT ) );
		$this->end_controls_section();
	}
}
