<?php

/*
 * InteractGoal - PHP port of the MCPE 0.14.3 InteractGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 019:
 *   InteractGoal::InteractGoal(Mob&, float, EntityType)        addr 0x004d57b8
 *   InteractGoal::InteractGoal(Mob&, float, EntityType, float)  addr 0x004d57dc
 *   InteractGoal::appendDebugInfo(std::string&) const          addr 0x004ccb38
 *   InteractGoal::~InteractGoal()                               addr 0x004a4960 / 0x004a497c
 *
 * The extracted vtable has no canUse/tick/stop overrides: InteractGoal
 * is exactly the LookAtPlayerGoal look-at behaviour (through the
 * LookAtMobGoal entity-type filter) but with required control flags 3
 * (MOVE|LOOK) instead of LOOK only - matching Java 1.8
 * EntityAIVillagerInteract (setMutexBits(3)) which additionally pulses
 * the trading particles on the client.
 *
 * Villager registration (src/world/Villager.cpp, Villager::init addr
 * 0x00542ffc):
 *   priority 9: InteractGoal(villager, 3.0, Player, 1.0) - always face
 *               players within 3 blocks (the trading range)
 *   priority 9: InteractGoal(villager, 5.0, Villager, 0.02)
 *
 * Deviation: the engine registers this goal with a single argument, so
 * the look type/range/probability default to the base LookAtPlayerGoal
 * values (Player, 8.0 blocks, 0.02) when not given.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\Player;

class InteractGoal extends LookAtPlayerGoal{

	/**
	 * @param Creature     $mob
	 * @param float        $range
	 * @param string|null  $lookClass entity class the mob faces
	 * @param float        $probability
	 */
	public function __construct(Creature $mob, $range = 8.0, $lookClass = null, $probability = 0.02){
		parent::__construct($mob, $range, $probability);
		if($lookClass !== null and $lookClass !== ""){
			$this->lookClass = $lookClass;
		}else{
			$this->lookClass = Player::class;
		}

		// ctor addr 0x004d57b8: setRequiredControlFlags(this, 3)
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK);
	}

	public function appendDebugInfo(&$builder){
		// addr 0x004ccb38: append("interact: ") + EntityTypeToString + ...
		$builder .= "interact: " . $this->lookClass;
	}
}
